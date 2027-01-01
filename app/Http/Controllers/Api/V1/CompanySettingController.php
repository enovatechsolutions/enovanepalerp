<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Services\AuditLogger;
use App\Support\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanySettingController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $context,
    ) {}

    public function show(): JsonResponse
    {
        $settings = CompanySetting::with('activeFiscalYear')->firstOrFail();

        return response()->json(['data' => $settings]);
    }

    public function update(Request $request): JsonResponse
    {
        $settings = CompanySetting::firstOrFail();

        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:200'],
            'legal_name' => ['required', 'string', 'max:200'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'vat_number' => ['nullable', 'regex:/^\d{9}$/'],
            'registration_number' => ['nullable', 'string', 'max:60'],
            'ird_office_name' => ['nullable', 'string', 'max:150'],
            'address_line_1' => ['nullable', 'string', 'max:200'],
            'address_line_2' => ['nullable', 'string', 'max:200'],
            'city' => ['required', 'string', 'max:100'],
            'province' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'website' => ['nullable', 'string', 'max:150'],
            'vat_filing_frequency' => ['required', 'in:monthly,trimester'],
            'default_vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'quotation_prefix' => ['required', 'string', 'max:20'],
            'sales_invoice_prefix' => ['required', 'string', 'max:20'],
            'purchase_invoice_prefix' => ['required', 'string', 'max:20'],
            'credit_note_prefix' => ['required', 'string', 'max:20'],
            'debit_note_prefix' => ['required', 'string', 'max:20'],
            'payment_prefix' => ['required', 'string', 'max:20'],
            'journal_entry_prefix' => ['required', 'string', 'max:20'],
            'ar_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'ap_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'output_vat_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'input_vat_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'reverse_charge_vat_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'tds_payable_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'tds_receivable_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'fx_gain_loss_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'retained_earnings_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'ird_reminders_enabled' => ['boolean'],
            'ird_reminder_bs_days' => ['nullable', 'array', 'min:1'],
            'ird_reminder_bs_days.*' => ['integer', 'min:1', 'max:25'],
            'ird_reminder_notify_roles' => ['boolean'],
            'ird_reminder_emails' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($settings, $validated): void {
            $old = $settings->toArray();
            $settings->update($validated);
            // The list of companies is read before a company is selected, so it has its own copy of the name.
            $this->context->currentOrFail()->update(['name' => $settings->company_name]);
            $this->auditLogger->log('company_settings.updated', $settings, $old, $settings->fresh()->toArray());
        });

        return response()->json(['data' => $settings->fresh('activeFiscalYear')]);
    }
}
