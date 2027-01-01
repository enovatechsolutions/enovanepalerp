<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TdsEntry;
use App\Models\Vendor;
use App\Services\FinancialReportService;
use App\Services\NepalVatReportService;
use App\Services\PayrollReportService;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly FinancialReportService $reportService,
        private readonly NepalVatReportService $vatService,
        private readonly PayrollReportService $payrollReportService,
    ) {}

    /**
     * Every signed-in user can open the dashboard, so each figure is null unless the user
     * holds the permission of the page that figure comes from.
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $canViewReports = $user->hasPermission('reports.view');
        $canViewSales = $user->hasPermission('sales.view');
        $canViewPurchases = $user->hasPermission('purchases.view');
        $canViewTds = $user->hasPermission('tds.view');
        $canViewVat = $user->hasPermission('vat_reports.view');

        $company = CompanySetting::with('activeFiscalYear.periods')->first();
        $todayAd = now()->toDateString();
        $todayBs = BikramSambatCalendar::adToBs($todayAd);
        $currentPeriodCode = $todayBs['vat_period'];

        $fy = $company?->activeFiscalYear;
        $fromDate = $fy ? $fy->start_date->toDateString() : now()->startOfYear()->toDateString();
        $toDate = $fy ? $fy->end_date->toDateString() : $todayAd;

        $pl = $canViewReports ? $this->reportService->profitAndLoss($fromDate, $toDate) : null;
        $bs = $canViewReports ? $this->reportService->balanceSheet($todayAd) : null;
        $cf = $canViewReports ? $this->reportService->cashFlowStatement($fromDate, $toDate) : null;

        $periodExists = FiscalPeriod::where('period_code', $currentPeriodCode)->exists();
        $vatSummary = $canViewVat && $periodExists ? $this->vatService->schedule7And10($currentPeriodCode) : null;

        $openReceivables = ! $canViewSales ? null : SalesInvoice::where('status', SalesInvoice::STATUS_POSTED)
            ->where('payment_status', '!=', SalesInvoice::PAYMENT_PAID)
            ->get()
            ->reduce(function (string $carry, SalesInvoice $inv) {
                $settledRatio = Money::gt($inv->grand_total, '0')
                    ? Money::div(
                        Money::add(Money::add($inv->paid_amount, $inv->credited_amount, 4), $inv->tds_withheld_amount, 4),
                        $inv->grand_total,
                        6
                    )
                    : '0';
                $remainingRatio = Money::sub('1', $settledRatio, 6);
                $remainingNpr = Money::round(Money::mul($inv->base_grand_total, $remainingRatio, 4), 2);

                return Money::add($carry, $remainingNpr, 2);
            }, '0.00');

        $openPayables = ! $canViewPurchases ? null : PurchaseInvoice::where('status', PurchaseInvoice::STATUS_POSTED)
            ->where('payment_status', '!=', PurchaseInvoice::PAYMENT_PAID)
            ->get()
            ->reduce(function (string $carry, PurchaseInvoice $bill) {
                $settledRatio = Money::gt($bill->net_payable_amount, '0')
                    ? Money::div(Money::add($bill->paid_amount, $bill->debited_amount, 4), $bill->net_payable_amount, 6)
                    : '0';
                $remainingRatio = Money::sub('1', $settledRatio, 6);
                $remainingNpr = Money::round(Money::mul($bill->base_net_payable_amount, $remainingRatio, 4), 2);

                return Money::add($carry, $remainingNpr, 2);
            }, '0.00');

        $pendingTdsPayable = ! $canViewTds ? null : Money::round(
            (string) TdsEntry::where('direction', 'payable')->where('status', 'pending')->sum('tds_amount_npr'),
            2
        );
        $pendingTdsReceivable = ! $canViewTds ? null : Money::round(
            (string) TdsEntry::where('direction', 'receivable')->where('status', 'pending')->sum('tds_amount_npr'),
            2
        );

        // Monthly BS Period Revenue vs Expense breakdown for active FY
        $periodSeries = $canViewReports ? [] : null;
        if ($canViewReports && $fy && $fy->periods) {
            foreach ($fy->periods as $p) {
                $pSales = Money::round(
                    (string) SalesInvoice::where('vat_period', $p->period_code)
                        ->where('status', SalesInvoice::STATUS_POSTED)
                        ->selectRaw('COALESCE(SUM(base_taxable_amount + base_zero_rated_amount + base_exempt_amount), 0) as total')
                        ->value('total'),
                    2
                );
                $pPurchases = Money::round(
                    (string) PurchaseInvoice::where('vat_period', $p->period_code)
                        ->where('status', PurchaseInvoice::STATUS_POSTED)
                        ->selectRaw('COALESCE(SUM(base_taxable_amount + base_exempt_amount + base_non_claimable_vat_amount), 0) as total')
                        ->value('total'),
                    2
                );
                $periodSeries[] = [
                    'period_code' => $p->period_code,
                    'label' => substr($p->month_name, 0, 3),
                    'month_name' => $p->month_name,
                    'is_current' => $p->period_code === $currentPeriodCode,
                    'revenue_npr' => $pSales,
                    'expense_npr' => $pPurchases,
                ];
            }
        }

        $recentInvoices = ! $canViewSales ? null : SalesInvoice::with('client:id,name,pan_number')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        $recentBills = ! $canViewPurchases ? null : PurchaseInvoice::with('vendor:id,name,pan_number')
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        $pendingSalaryEtds = $user->hasPermission('payroll.view')
            ? ($this->payrollReportService->taxDeductionsAndDeposits($fy?->id)['summary']['pending_etds_remittance_npr'] ?? '0.00')
            : null;

        $negativeBanks = ! $user->hasPermission('accounts.view') ? null : BankAccount::with('coaAccount:id,code,name')
            ->where('is_active', true)
            ->get()
            ->map(function (BankAccount $bank) {
                $dr = (string) JournalEntryLine::where('account_id', $bank->coa_account_id)
                    ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]))
                    ->sum('debit_npr');
                $cr = (string) JournalEntryLine::where('account_id', $bank->coa_account_id)
                    ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]))
                    ->sum('credit_npr');
                $bal = Money::sub($dr, $cr, 2);

                return [
                    'id' => $bank->id,
                    'account_name' => $bank->account_name,
                    'coa_code' => $bank->coaAccount?->code,
                    'balance_npr' => $bal,
                ];
            })
            ->filter(fn ($row) => Money::lt($row['balance_npr'], '0'))
            ->values();

        $daysToVatDue = $vatSummary
            ? (int) CarbonImmutable::parse($todayAd)->diffInDays(CarbonImmutable::parse($vatSummary['schedule_10']['due_date']), false)
            : null;

        return response()->json([
            'data' => [
                'company' => $user->hasPermission('settings.view') ? $company : null,
                'today_ad' => $todayAd,
                'today_bs' => $todayBs,
                'kpis' => [
                    'cash_balance_npr' => $cf['closing_cash_npr'] ?? null,
                    'accounts_receivable_npr' => $openReceivables,
                    'accounts_payable_npr' => $openPayables,
                    'fy_revenue_npr' => $pl['total_revenue_npr'] ?? null,
                    'fy_expense_npr' => $pl['total_expense_npr'] ?? null,
                    'fy_net_profit_npr' => $pl['net_profit_npr'] ?? null,
                    'total_assets_npr' => $bs['total_assets_npr'] ?? null,
                    'pending_tds_payable_npr' => $pendingTdsPayable,
                    'pending_tds_receivable_npr' => $pendingTdsReceivable,
                    'pending_salary_etds_npr' => $pendingSalaryEtds,
                    'client_count' => $user->hasPermission('clients.view') ? Client::count() : null,
                    'vendor_count' => $user->hasPermission('vendors.view') ? Vendor::count() : null,
                    'posted_je_count' => $user->hasPermission('journals.view')
                        ? JournalEntry::where('status', JournalEntry::STATUS_POSTED)->count()
                        : null,
                ],
                'vat' => $vatSummary ? [
                    'period_code' => $currentPeriodCode,
                    'month_name' => $todayBs['month_name'],
                    'due_date' => $vatSummary['schedule_10']['due_date'],
                    'days_to_due' => $daysToVatDue,
                    'status' => $vatSummary['schedule_10']['status'],
                    'settlement_status' => $vatSummary['schedule_10']['settlement_status'],
                    'output_vat_npr' => $vatSummary['schedule_7']['total_output_vat_npr'],
                    'claimable_input_vat_npr' => $vatSummary['schedule_7']['claimable_input_vat_npr'],
                    'non_claimable_input_vat_npr' => $vatSummary['schedule_7']['non_claimable_input_vat_npr'],
                    'net_vat_payable_npr' => $vatSummary['schedule_7']['net_vat_payable_npr'],
                    'closing_credit_npr' => $vatSummary['schedule_7']['closing_credit_carried_forward_npr'],
                ] : null,
                'compliance_alerts' => [
                    'pending_salary_etds_npr' => $pendingSalaryEtds,
                    'pending_vendor_tds_npr' => $pendingTdsPayable,
                    'days_to_vat_due' => $daysToVatDue,
                    'vat_period' => $currentPeriodCode,
                    'vat_status' => $vatSummary['schedule_10']['status'] ?? null,
                    'vat_settlement_status' => $vatSummary['schedule_10']['settlement_status'] ?? null,
                    'vat_payable_npr' => $canViewVat ? ($vatSummary['schedule_7']['net_vat_payable_npr'] ?? '0.00') : null,
                    'negative_bank_accounts' => $negativeBanks,
                ],
                'period_series' => $periodSeries,
                'recent_invoices' => $recentInvoices,
                'recent_bills' => $recentBills,
            ],
        ]);
    }
}
