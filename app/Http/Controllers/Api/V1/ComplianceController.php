<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdvanceTaxInstallment;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\IrdReminderLog;
use App\Services\AuditLogger;
use App\Services\CorporateTaxComputationService;
use App\Services\FinancialReportService;
use App\Services\IrdReminderService;
use App\Services\JournalPostingService;
use App\Services\NepalVatReportService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

class ComplianceController extends Controller
{
    public function __construct(
        private readonly NepalVatReportService $vatService,
        private readonly FinancialReportService $reportService,
        private readonly CorporateTaxComputationService $taxComputationService,
        private readonly IrdReminderService $reminderService,
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function annex13(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'threshold' => ['nullable', 'numeric', 'min:0'],
        ]);

        $fyId = $validated['fiscal_year_id']
            ?? CompanySetting::current()?->active_fiscal_year_id
            ?? FiscalYear::orderByDesc('id')->value('id');

        if (! $fyId) {
            return response()->json(['message' => 'No fiscal year available.'], 422);
        }

        return response()->json([
            'data' => $this->vatService->annex13Report(
                (int) $fyId,
                (string) ($validated['threshold'] ?? '100000.00'),
            ),
        ]);
    }

    public function advanceTaxIndex(Request $request): JsonResponse
    {
        $fyId = $request->integer('fiscal_year_id')
            ?: CompanySetting::current()?->active_fiscal_year_id
            ?: FiscalYear::orderByDesc('id')->value('id');

        $fy = FiscalYear::with('periods')->findOrFail($fyId);

        $this->ensureInstallmentsSeeded($fy);

        $installments = AdvanceTaxInstallment::with(['bankAccount:id,bank_name,account_name', 'journalEntry:id,entry_number', 'attachments'])
            ->where('fiscal_year_id', $fy->id)
            ->orderBy('installment_number')
            ->get();

        $pnl = $this->reportService->profitAndLoss($fy->start_date->toDateString(), $fy->end_date->toDateString());

        return response()->json([
            'data' => [
                'fiscal_year' => $fy,
                'ytd_net_profit_npr' => $pnl['net_profit_npr'] ?? '0.00',
                'installments' => $installments,
            ],
        ]);
    }

    public function updateAdvanceTaxEstimate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'estimated_annual_profit_npr' => ['required', 'numeric', 'min:0'],
            'tax_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $fy = FiscalYear::with('periods')->findOrFail($validated['fiscal_year_id']);
        $this->ensureInstallmentsSeeded($fy);

        $profit = Money::round((string) $validated['estimated_annual_profit_npr'], 2);
        $rate = (string) $validated['tax_rate_percent'];
        $annualTax = Money::percent($profit, $rate, 2);

        $rows = AdvanceTaxInstallment::where('fiscal_year_id', $fy->id)->orderBy('installment_number')->get();
        foreach ($rows as $row) {
            $target = Money::percent($annualTax, $row->cumulative_target_percent, 2);
            $row->update([
                'estimated_annual_profit_npr' => Money::normalize($profit, 4),
                'tax_rate_percent' => Money::normalize($rate, 4),
                'estimated_annual_tax_npr' => Money::normalize($annualTax, 4),
                'cumulative_target_amount_npr' => Money::normalize($target, 4),
            ]);
        }

        $this->auditLogger->log('advance_tax.estimate_updated', $fy, null, [
            'estimated_annual_profit_npr' => $profit,
            'tax_rate_percent' => $rate,
            'estimated_annual_tax_npr' => $annualTax,
        ]);

        return response()->json([
            'data' => AdvanceTaxInstallment::where('fiscal_year_id', $fy->id)->orderBy('installment_number')->get(),
        ]);
    }

    public function payAdvanceTax(Request $request, AdvanceTaxInstallment $advanceTaxInstallment): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_date' => ['required', 'date'],
            'amount_npr' => ['required', 'numeric', 'gt:0'],
            'voucher_no' => ['required', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $updated = DB::transaction(function () use ($advanceTaxInstallment, $validated) {
                $locked = AdvanceTaxInstallment::lockForUpdate()->findOrFail($advanceTaxInstallment->id);
                if ($locked->status === 'paid') {
                    throw new LogicException("{$locked->installment_label} is already marked paid.");
                }

                $advAccId = Account::where('code', '1250')->value('id')
                    ?? throw new LogicException('Account 1250 (Advance Income Tax Receivable) is missing.');
                $bank = BankAccount::findOrFail($validated['bank_account_id']);
                $amount = Money::round((string) $validated['amount_npr'], 2);

                $je = $this->journalService->createAndPost(
                    entryDate: $validated['payment_date'],
                    description: "Advance Income Tax ({$locked->installment_label}) — Voucher {$validated['voucher_no']}",
                    lines: [
                        [
                            'account_id' => $advAccId,
                            'description' => "Sec 94 Advance Tax — {$locked->installment_label}",
                            'debit_npr' => $amount,
                            'credit_npr' => '0',
                        ],
                        [
                            'account_id' => $bank->coa_account_id,
                            'description' => "Paid via {$bank->account_name} (Voucher {$validated['voucher_no']})",
                            'debit_npr' => '0',
                            'credit_npr' => $amount,
                        ],
                    ],
                    sourceType: AdvanceTaxInstallment::class,
                    sourceId: $locked->id,
                );

                $locked->update([
                    'paid_amount_npr' => Money::normalize($amount, 4),
                    'payment_date' => $validated['payment_date'],
                    'voucher_no' => $validated['voucher_no'],
                    'bank_account_id' => $bank->id,
                    'journal_entry_id' => $je->id,
                    'status' => 'paid',
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);

                $this->auditLogger->log('advance_tax.paid', $locked, null, [
                    'installment' => $locked->installment_label,
                    'amount_npr' => $amount,
                    'voucher_no' => $validated['voucher_no'],
                ]);

                return $locked->fresh(['bankAccount:id,bank_name,account_name', 'journalEntry:id,entry_number', 'attachments']);
            });

            return response()->json(['data' => $updated]);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function taxComputation(Request $request): JsonResponse
    {
        $fyId = $request->integer('fiscal_year_id')
            ?: CompanySetting::current()?->active_fiscal_year_id
            ?: FiscalYear::orderByDesc('id')->value('id');

        if (! $fyId) {
            return response()->json(['message' => 'No fiscal year available.'], 422);
        }

        return response()->json([
            'data' => $this->taxComputationService->compute((int) $fyId),
        ]);
    }

    public function saveTaxComputation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'corporate_tax_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'it_export_concession_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'accelerated_depreciation_eligible' => ['boolean'],
            'brought_forward_loss_npr' => ['nullable', 'numeric', 'min:0'],
            'other_disallowed_expenses_npr' => ['nullable', 'numeric', 'min:0'],
            'tax_exempt_income_npr' => ['nullable', 'numeric', 'min:0'],
            'pollution_control_expense_npr' => ['nullable', 'numeric', 'min:0'],
            'rd_expense_npr' => ['nullable', 'numeric', 'min:0'],
            'donation_amount_npr' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'finalize' => ['boolean'],
            'post_provision_je' => ['boolean'],
            'provision_date' => ['nullable', 'date'],
        ]);

        if ((! empty($validated['finalize']) || ! empty($validated['post_provision_je']))
            && ! $request->user()->hasPermission('vat_reports.finalize')
            && ! $request->user()->hasPermission('journals.post')
        ) {
            return response()->json(['message' => 'Forbidden: missing permission to finalize tax computation or post provision.'], 403);
        }

        try {
            $saved = $this->taxComputationService->saveComputation(
                fiscalYearId: (int) $validated['fiscal_year_id'],
                data: $validated,
                finalize: (bool) ($validated['finalize'] ?? false),
                postProvisionJe: (bool) ($validated['post_provision_je'] ?? false),
                provisionDate: $validated['provision_date'] ?? null,
            );

            return response()->json([
                'data' => $this->taxComputationService->compute((int) $validated['fiscal_year_id']),
                'record' => $saved,
            ]);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function remindersIndex(Request $request): JsonResponse
    {
        $settings = CompanySetting::current();
        $adDate = $request->filled('date') ? $request->string('date')->toString() : null;
        $summary = $this->reminderService->buildDueFilingSummary($adDate);
        $recipients = $settings ? $this->reminderService->resolveRecipients($settings) : [];
        $logs = IrdReminderLog::with('triggerUser:id,name')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json([
            'data' => [
                'settings' => [
                    'ird_reminders_enabled' => $settings?->ird_reminders_enabled ?? true,
                    'ird_reminder_bs_days' => $settings?->ird_reminder_bs_days ?? [15, 20],
                    'ird_reminder_notify_roles' => $settings?->ird_reminder_notify_roles ?? true,
                    'ird_reminder_emails' => $settings?->ird_reminder_emails ?? '',
                ],
                'resolved_recipients' => $recipients,
                'preview_summary' => $summary,
                'logs' => $logs,
            ],
        ]);
    }

    public function sendReminderNow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'override_emails' => ['nullable', 'string', 'max:2000'],
        ]);

        $overrideList = null;
        if (! empty($validated['override_emails'])) {
            $overrideList = preg_split('/[\s,;]+/', (string) $validated['override_emails']) ?: [];
        }

        $result = $this->reminderService->processReminders(
            adDate: $validated['date'] ?? null,
            forceSend: true,
            overrideEmails: $overrideList,
        );

        $status = $result['action'] === 'failed' ? 422 : 200;

        return response()->json([
            'action' => $result['action'],
            'message' => $result['reason'],
            'data' => $result['log'],
            'summary' => $result['summary'],
        ], $status);
    }

    private function ensureInstallmentsSeeded(FiscalYear $fy): void
    {
        $periods = $fy->periods->keyBy('bs_month');
        $milestones = [
            [1, '1st Installment — Poush End (40%)', 9, '40.0000'],
            [2, '2nd Installment — Chaitra End (70%)', 12, '70.0000'],
            [3, '3rd Installment — Ashad End (100%)', 3, '100.0000'],
        ];

        foreach ($milestones as [$num, $label, $bsMonth, $pct]) {
            $period = $periods->get($bsMonth);
            AdvanceTaxInstallment::firstOrCreate(
                ['fiscal_year_id' => $fy->id, 'installment_number' => $num],
                [
                    'installment_label' => $label,
                    'due_bs_period' => $period?->period_code ?? sprintf('%d-%02d', $fy->start_bs_year, $bsMonth),
                    'due_date' => $period?->end_date?->toDateString(),
                    'estimated_annual_profit_npr' => '0.0000',
                    'tax_rate_percent' => '25.0000',
                    'estimated_annual_tax_npr' => '0.0000',
                    'cumulative_target_percent' => $pct,
                    'cumulative_target_amount_npr' => '0.0000',
                    'paid_amount_npr' => '0.0000',
                    'status' => 'pending',
                ]
            );
        }
    }
}
