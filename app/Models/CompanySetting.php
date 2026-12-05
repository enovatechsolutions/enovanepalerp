<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanySetting extends Model
{
    protected $fillable = [
        'company_name',
        'legal_name',
        'pan_number',
        'vat_number',
        'registration_number',
        'ird_office_name',
        'address_line_1',
        'address_line_2',
        'city',
        'province',
        'country',
        'phone',
        'email',
        'website',
        'base_currency_code',
        'vat_filing_frequency',
        'default_vat_rate',
        'active_fiscal_year_id',
        'quotation_prefix',
        'sales_invoice_prefix',
        'purchase_invoice_prefix',
        'credit_note_prefix',
        'debit_note_prefix',
        'payment_prefix',
        'journal_entry_prefix',
        'ar_account_id',
        'ap_account_id',
        'output_vat_account_id',
        'input_vat_account_id',
        'reverse_charge_vat_account_id',
        'tds_payable_account_id',
        'tds_receivable_account_id',
        'fx_gain_loss_account_id',
        'retained_earnings_account_id',
        'ird_compliance_disclaimer',
        'ird_reminders_enabled',
        'ird_reminder_bs_days',
        'ird_reminder_notify_roles',
        'ird_reminder_emails',
    ];

    protected function casts(): array
    {
        return [
            'default_vat_rate' => 'decimal:4',
            'ird_reminders_enabled' => 'boolean',
            'ird_reminder_bs_days' => 'array',
            'ird_reminder_notify_roles' => 'boolean',
        ];
    }

    public function activeFiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'active_fiscal_year_id');
    }

    public static function current(): ?self
    {
        return self::query()->first();
    }
}
