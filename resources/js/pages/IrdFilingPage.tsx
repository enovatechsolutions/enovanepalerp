import React, { useEffect, useState } from 'react';
import { Check, Copy, Download, FileCheck2, Mail, Printer } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { companyFileTag, downloadCsv } from '../lib/csv';
import { availableVatPeriod, currentVatPeriod, VatPeriodOption, vatPeriodOptions } from '../lib/vatPeriods';
import { AttachmentRecord, BankAccount, FiscalYear, Schedule2PoolRow, TaxRate, TdsCategory } from '../types';

interface IrdSummaryPayload {
    vat_period: string;
    period_info: {
        period_code: string;
        month_name: string;
        bs_year: number;
        start_date: string;
        end_date: string;
        vat_due_date: string;
        fiscal_year?: { code: string } | null;
    };
    taxpayer: {
        legal_name: string;
        pan_number: string | null;
        vat_number: string | null;
        ird_office_name: string | null;
        vat_filing_frequency: string;
        disclaimer: string | null;
    };
    vat_portal_boxes: {
        vat_return_id: number | null;
        taxable_sales_npr: string;
        output_vat_npr: string;
        reverse_charge_output_vat_npr: string;
        export_sales_npr: string;
        exempt_sales_npr: string;
        total_sales_npr: string;
        total_output_vat_npr: string;
        local_taxable_purchases_npr: string;
        local_claimable_input_vat_npr: string;
        import_taxable_purchases_npr: string;
        import_claimable_input_vat_npr: string;
        exempt_purchases_npr: string;
        non_claimable_input_vat_npr: string;
        total_purchases_npr: string;
        total_claimable_input_vat_npr: string;
        opening_credit_npr: string;
        net_vat_position_npr: string;
        vat_payable_npr: string;
        excess_credit_carried_forward_npr: string;
        due_date: string;
        status: string;
        settlement_status: string;
        ird_submission_no: string | null;
        payment_voucher_no: string | null;
        payment_date: string | null;
        finalized_at: string | null;
    };
    sales_register: {
        sno: number;
        bs_date: string;
        invoice_number: string;
        buyer_name: string;
        buyer_pan: string | null;
        taxable_sales_npr: string;
        output_vat_npr: string;
        total_sales_npr: string;
    }[];
    purchase_register: {
        sno: number;
        bs_date: string;
        bill_number: string;
        vendor_invoice_or_customs_no: string;
        supplier_name: string;
        supplier_pan: string | null;
        taxable_purchase_npr: string;
        claimable_input_vat_npr: string;
        total_purchase_npr: string;
    }[];
    etds_rows: {
        sno: number;
        source_category: string;
        source_ref: string;
        withholdee_pan: string | null;
        withholdee_name: string;
        payment_date_bs: string;
        payment_date_ad: string | null;
        payment_amount_npr: string;
        tds_amount_npr: string;
        revenue_code: string;
        tds_type_label: string;
        deposit_status: string;
        voucher_no: string | null;
    }[];
    voucher_summary: {
        revenue_head: string;
        total_assessed_npr: string;
        deposited_npr: string;
        pending_npr: string;
        status: string;
    }[];
}

interface Annex13Row {
    party_type: string;
    party_id: number;
    code: string;
    name: string;
    pan_number: string | null;
    taxable_amount_npr: string;
    exempt_or_zero_npr: string;
    vat_amount_npr: string;
    total_transaction_npr: string;
    settled_amount_npr: string;
    closing_balance_npr: string;
    exceeds_threshold: boolean;
}

interface AdvanceTaxRow {
    id: number;
    installment_number: number;
    installment_label: string;
    due_bs_period: string;
    due_date: string | null;
    estimated_annual_profit_npr: string;
    tax_rate_percent: string;
    estimated_annual_tax_npr: string;
    cumulative_target_percent: string;
    cumulative_target_amount_npr: string;
    paid_amount_npr: string;
    payment_date: string | null;
    voucher_no: string | null;
    status: string;
    journal_entry?: { id: number; entry_number: string } | null;
    attachments?: AttachmentRecord[];
}

interface TaxComputationPayload {
    fiscal_year: FiscalYear;
    saved_record: {
        id: number;
        status: 'draft' | 'finalized';
        accelerated_depreciation_eligible: boolean;
        provision_journal_entry?: { id: number; entry_number: string } | null;
    } | null;
    filing_deadlines: {
        form_type: string;
        sec96_due_bs: string;
        sec96_due_ad: string;
        sec98_extended_bs: string;
        sec98_extended_ad: string;
    };
    statutory_limits: {
        sec12_donation_fixed_cap_npr: string;
        sec21_cash_payment_limit_npr: string;
    };
    accounting_summary: {
        total_revenue_npr: string;
        export_revenue_npr: string;
        export_share_percent: number;
        total_expense_npr: string;
        gl_income_tax_provision_5300_npr: string;
        accounting_net_profit_before_tax_npr: string;
    };
    add_backs: {
        accounting_depreciation_5200_npr: string;
        gl_repairs_5210_added_back_npr: string;
        gl_donations_5230_added_back_npr: string;
        gl_pollution_rd_5240_added_back_npr: string;
        sec21_reimbursement_disallowed_npr: string;
        sec21_cash_vendor_payments_over_25k_npr: string;
        other_disallowed_expenses_npr: string;
        balancing_charge_income_npr: string;
        total_add_backs_npr: string;
    };
    deductions: {
        tax_exempt_income_npr: string;
        schedule2_tax_depreciation_npr: string;
        sec16_allowable_repairs_npr: string;
        sec16_excess_repair_capitalized_npr: string;
        assessable_income_before_caps_npr: string;
        sec17_pollution_actual_npr: string;
        sec18_rd_actual_npr: string;
        sec17_18_actual_npr: string;
        sec17_18_50pct_cap_npr: string;
        sec17_18_allowable_npr: string;
        sec17_18_excess_to_pool_d_npr: string;
        adjusted_taxable_income_npr: string;
        sec12_donation_actual_npr: string;
        sec12_donation_cap_npr: string;
        sec12_donation_allowable_npr: string;
        sec20_brought_forward_loss_npr: string;
        sec20_loss_offset_applied_npr: string;
        sec20_loss_carried_forward_npr: string;
    };
    tax_calculation: {
        net_taxable_income_npr: string;
        corporate_tax_rate_percent: string;
        it_export_concession_percent: string;
        it_export_concession_allowed_percent: string;
        effective_export_tax_rate_percent: string;
        domestic_taxable_income_npr: string;
        export_taxable_income_npr: string;
        domestic_tax_npr: string;
        export_tax_npr: string;
        total_tax_liability_npr: string;
    };
    tax_credits: {
        sec94_advance_tax_paid_npr: string;
        tds_receivable_verified_npr: string;
        tds_receivable_pending_npr: string;
        total_tax_credits_npr: string;
        net_tax_payable_npr: string;
        excess_credit_refundable_npr: string;
    };
    schedule_2_pools: Schedule2PoolRow[];
    cash_disbursements_over_25k: { payment_number: string; payment_date: string; bs_date: string; amount_npr: string }[];
}

export function IrdFilingPage() {
    const { company, hasPermission } = useAuth();
    const canEstimate = hasPermission('vat_reports.finalize');
    const canPayTax = hasPermission('payments.post');

    const [tab, setTab] = useState<'monthly' | 'annex13' | 'advance' | 'd03' | 'guide' | 'reminders'>('monthly');
    const [periodCode, setPeriodCode] = useState(() => currentVatPeriod());
    const [periods, setPeriods] = useState<VatPeriodOption[]>([]);
    const [fiscalYears, setFiscalYears] = useState<FiscalYear[]>([]);
    const [selectedFyId, setSelectedFyId] = useState('');
    const [data, setData] = useState<IrdSummaryPayload | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    // Annex 13
    const [threshold, setThreshold] = useState('100000');
    const [annex13, setAnnex13] = useState<{
        fiscal_year: FiscalYear;
        threshold_npr: string;
        customers: Annex13Row[];
        suppliers: Annex13Row[];
    } | null>(null);

    // Advance Tax (Sec 94)
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [ytdProfit, setYtdProfit] = useState('0.00');
    const [installments, setInstallments] = useState<AdvanceTaxRow[]>([]);
    const [estProfit, setEstProfit] = useState('');
    const [taxRate, setTaxRate] = useState('25');
    const [payModal, setPayModal] = useState<AdvanceTaxRow | null>(null);
    const [payForm, setPayForm] = useState({
        bank_account_id: '',
        payment_date: new Date().toISOString().slice(0, 10),
        amount_npr: '',
        voucher_no: '',
    });

    // D-03 Tax Computation
    const [d03, setD03] = useState<TaxComputationPayload | null>(null);
    const [d03Form, setD03Form] = useState({
        corporate_tax_rate_percent: '25',
        it_export_concession_percent: '0',
        accelerated_depreciation_eligible: false,
        brought_forward_loss_npr: '0',
        other_disallowed_expenses_npr: '0',
        tax_exempt_income_npr: '0',
        pollution_control_expense_npr: '0',
        rd_expense_npr: '0',
        donation_amount_npr: '0',
        provision_date: new Date().toISOString().slice(0, 10),
    });

    // Filing Guide & Live Rates Reference
    const [guideSlabs, setGuideSlabs] = useState<
        { id: number; slab_order: number; slab_name: string; min_amount: string; max_amount: string | null; rate_percent: string; is_sst_slab: boolean }[]
    >([]);
    const [guideTds, setGuideTds] = useState<TdsCategory[]>([]);
    const [guideVat, setGuideVat] = useState<TaxRate[]>([]);

    // Email Reminders
    const [remindersData, setRemindersData] = useState<{
        settings: {
            ird_reminders_enabled: boolean;
            ird_reminder_bs_days: number[];
            ird_reminder_notify_roles: boolean;
            ird_reminder_emails: string;
        };
        resolved_recipients: string[];
        preview_summary: {
            today_bs: string;
            today_ad: string;
            due_period_code: string;
            due_period_label: string;
            due_date_bs: string;
            due_date_ad: string;
            days_remaining: number;
            has_pending_filings: boolean;
            vat_summary: {
                status: string;
                settlement_status: string;
                vat_payable_npr: string;
                excess_credit_npr: string;
            } | null;
            pending_remittances: { head: string; pending_npr: string }[];
            other_due_filings: string[];
        };
        logs: {
            id: number;
            reminder_type: string;
            bs_period: string;
            bs_trigger_date: string;
            bs_day: number;
            recipient_emails: string[];
            status: string;
            error_message: string | null;
            sent_at: string | null;
        }[];
    } | null>(null);
    const [testDate, setTestDate] = useState(new Date().toISOString().slice(0, 10));
    const [overrideEmails, setOverrideEmails] = useState('');
    const [sendingReminder, setSendingReminder] = useState(false);

    useEffect(() => {
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years')
            .then((res) => {
                setFiscalYears(res.data);
                const active = res.data.find((f) => f.is_active) ?? res.data[0];
                if (active) {
                    setSelectedFyId(String(active.id));
                }
                const options = vatPeriodOptions(res.data);
                setPeriods(options);
                setPeriodCode((wanted) => availableVatPeriod(wanted, options));
            })
            .catch(() => {});

        apiRequest<{ data: BankAccount[] }>('/bank-accounts')
            .then((r) => {
                const npr = r.data.filter((b) => b.currency_code === 'NPR');
                setBanks(npr);
                if (npr[0]) {
                    setPayForm((p) => ({ ...p, bank_account_id: String(npr[0].id) }));
                }
            })
            .catch(() => {});
    }, []);

    useEffect(() => {
        if (tab === 'monthly') {
            setError(null);
            apiRequest<{ data: IrdSummaryPayload }>(`/vat-reports/ird-portal-summary?vat_period=${periodCode}`)
                .then((r) => setData(r.data))
                .catch((err) => setError(err instanceof ApiError ? err.message : 'Unable to load IRD filing sheet'));
        }
    }, [tab, periodCode]);

    const loadAnnex13 = () => {
        if (!selectedFyId) return;
        apiRequest<{ data: typeof annex13 }>(`/reports/annex-13?fiscal_year_id=${selectedFyId}&threshold=${threshold}`)
            .then((r) => setAnnex13(r.data))
            .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load Annex 13'));
    };

    const loadAdvanceTax = () => {
        if (!selectedFyId) return;
        apiRequest<{
            data: { ytd_net_profit_npr: string; installments: AdvanceTaxRow[] };
        }>(`/advance-tax-installments?fiscal_year_id=${selectedFyId}`)
            .then((r) => {
                setYtdProfit(r.data.ytd_net_profit_npr);
                setInstallments(r.data.installments);
                const first = r.data.installments[0];
                if (first && !estProfit) {
                    setEstProfit(String(Number(first.estimated_annual_profit_npr || r.data.ytd_net_profit_npr)));
                    setTaxRate(String(Number(first.tax_rate_percent || 25)));
                }
            })
            .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load Advance Tax'));
    };

    const loadD03 = () => {
        if (!selectedFyId) return;
        apiRequest<{ data: TaxComputationPayload }>(`/tax-computation?fiscal_year_id=${selectedFyId}`)
            .then((r) => {
                setD03(r.data);
                setD03Form((prev) => ({
                    ...prev,
                    corporate_tax_rate_percent: String(Number(r.data.tax_calculation.corporate_tax_rate_percent)),
                    it_export_concession_percent: String(Number(r.data.tax_calculation.it_export_concession_percent)),
                    accelerated_depreciation_eligible: r.data.saved_record?.accelerated_depreciation_eligible ?? false,
                    brought_forward_loss_npr: String(Number(r.data.deductions.sec20_brought_forward_loss_npr)),
                    other_disallowed_expenses_npr: String(Number(r.data.add_backs.other_disallowed_expenses_npr)),
                    tax_exempt_income_npr: String(Number(r.data.deductions.tax_exempt_income_npr)),
                    pollution_control_expense_npr: String(Number(r.data.deductions.sec17_pollution_actual_npr)),
                    rd_expense_npr: String(Number(r.data.deductions.sec18_rd_actual_npr)),
                    donation_amount_npr: String(Number(r.data.deductions.sec12_donation_actual_npr)),
                }));
            })
            .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load D-03 tax computation'));
    };

    const sec17And18Claimed = Number(d03Form.pollution_control_expense_npr || 0) + Number(d03Form.rd_expense_npr || 0);

    const saveD03 = async (finalize: boolean, postProvisionJe: boolean) => {
        if (!selectedFyId) return;
        setError(null);
        setMessage(null);
        try {
            const res = await apiRequest<{ data: TaxComputationPayload }>('/tax-computation', {
                method: 'POST',
                body: JSON.stringify({
                    fiscal_year_id: Number(selectedFyId),
                    corporate_tax_rate_percent: Number(d03Form.corporate_tax_rate_percent),
                    it_export_concession_percent: Number(d03Form.it_export_concession_percent),
                    accelerated_depreciation_eligible: d03Form.accelerated_depreciation_eligible,
                    brought_forward_loss_npr: Number(d03Form.brought_forward_loss_npr || 0),
                    other_disallowed_expenses_npr: Number(d03Form.other_disallowed_expenses_npr || 0),
                    tax_exempt_income_npr: Number(d03Form.tax_exempt_income_npr || 0),
                    pollution_control_expense_npr: Number(d03Form.pollution_control_expense_npr || 0),
                    rd_expense_npr: Number(d03Form.rd_expense_npr || 0),
                    donation_amount_npr: Number(d03Form.donation_amount_npr || 0),
                    finalize,
                    post_provision_je: postProvisionJe,
                    provision_date: d03Form.provision_date,
                }),
            });
            setD03(res.data);
            setMessage(
                finalize
                    ? 'D-03 Tax Computation finalized cleanly.'
                    : 'D-03 Tax Computation parameters saved and recalculated.'
            );
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save D-03 computation');
        }
    };

    const loadGuideRates = () => {
        if (selectedFyId) {
            apiRequest<{ data: typeof guideSlabs }>(`/payroll-tax-slabs?fiscal_year_id=${selectedFyId}`)
                .then((r) => setGuideSlabs(r.data))
                .catch(() => {});
        }
        apiRequest<{ data: TdsCategory[] }>('/tds-categories')
            .then((r) => setGuideTds(r.data))
            .catch(() => {});
        apiRequest<{ data: TaxRate[] }>('/tax-rates')
            .then((r) => setGuideVat(r.data))
            .catch(() => {});
    };

    const loadReminders = (dateOverride?: string) => {
        const qs = dateOverride ? `?date=${dateOverride}` : '';
        apiRequest<{ data: typeof remindersData }>(`/ird-reminders${qs}`)
            .then((r) => setRemindersData(r.data))
            .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load email reminders'));
    };

    const sendReminderNow = async () => {
        setSendingReminder(true);
        setError(null);
        setMessage(null);
        try {
            const res = await apiRequest<{ action: string; message: string }>('/ird-reminders/send-now', {
                method: 'POST',
                body: JSON.stringify({
                    date: testDate,
                    override_emails: overrideEmails.trim() || null,
                }),
            });
            if (res.action === 'sent') {
                setMessage(res.message);
            } else {
                setError(res.message);
            }
            loadReminders(testDate);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to send reminder email');
        } finally {
            setSendingReminder(false);
        }
    };

    useEffect(() => {
        if (tab === 'annex13') loadAnnex13();
        if (tab === 'advance') loadAdvanceTax();
        if (tab === 'd03') loadD03();
        if (tab === 'guide') loadGuideRates();
        if (tab === 'reminders') loadReminders(testDate);
    }, [tab, selectedFyId, threshold]);

    const copySummary = async () => {
        if (!data) return;
        const v = data.vat_portal_boxes;
        const etdsLines =
            data.etds_rows.length === 0
                ? '  None'
                : data.etds_rows
                      .map(
                          (r) =>
                              `  - PAN: ${r.withholdee_pan ?? 'N/A'} | ${r.withholdee_name} | Date BS: ${r.payment_date_bs} | Payment: ${r.payment_amount_npr} | TDS: ${r.tds_amount_npr} | Head: ${r.tds_type_label} [${r.deposit_status}]`
                      )
                      .join('\n');

        const text = [
            `IRD PORTAL FILING SUMMARY — ${data.period_info.period_code} (${data.period_info.month_name} ${data.period_info.bs_year})`,
            `Taxpayer: ${data.taxpayer.legal_name} | PAN/VAT: ${data.taxpayer.pan_number ?? 'N/A'} | IRO: ${data.taxpayer.ird_office_name ?? ''}`,
            `Due Date: ${v.due_date} | VAT Return Status: ${v.status.toUpperCase()} (${v.settlement_status.toUpperCase()})`,
            ``,
            `[VAT RETURN — SCHEDULE 10]`,
            `Taxable Sales: NPR ${v.taxable_sales_npr} | Output VAT (13%): NPR ${v.output_vat_npr}`,
            `Export Sales (0%): NPR ${v.export_sales_npr} | Exempt Sales: NPR ${v.exempt_sales_npr}`,
            `Local Taxable Purchases: NPR ${v.local_taxable_purchases_npr} | Claimable Input VAT: NPR ${v.local_claimable_input_vat_npr}`,
            `Opening VAT Credit: NPR ${v.opening_credit_npr}`,
            `Net VAT Payable: NPR ${v.vat_payable_npr} | Excess Credit C/F: NPR ${v.excess_credit_carried_forward_npr}`,
            ``,
            `[e-TDS WITHHOLDEE ENTRY]`,
            etdsLines,
        ].join('\n');

        await navigator.clipboard.writeText(text);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    const exportEtdsCsv = () => {
        if (!data) return;
        downloadCsv(
            `ird-etds-${companyFileTag(company)}-${data.vat_period}.csv`,
            ['S.N.', 'Withholdee PAN', 'Withholdee Name', 'Source Category', 'Ref #', 'Payment Date (BS)', 'Payment Date (AD)', 'Payment Amount (NPR)', 'TDS Amount (NPR)', 'Revenue Code', 'TDS Head', 'Deposit Status', 'Voucher Ref'],
            data.etds_rows.map((r) => [
                r.sno,
                r.withholdee_pan,
                r.withholdee_name,
                r.source_category,
                r.source_ref,
                r.payment_date_bs,
                r.payment_date_ad,
                r.payment_amount_npr,
                r.tds_amount_npr,
                r.revenue_code,
                r.tds_type_label,
                r.deposit_status,
                r.voucher_no,
            ])
        );
    };

    const exportAnnex13Csv = () => {
        if (!annex13) return;
        const rows = [...annex13.customers, ...annex13.suppliers];
        downloadCsv(
            `ird-annex-13-${companyFileTag(company)}-fy-${annex13.fiscal_year.code.replace('/', '-')}.csv`,
            ['Type', 'Code', 'Party Name', 'PAN Number', 'Taxable (NPR)', 'Exempt/Zero (NPR)', 'VAT (NPR)', 'Total Annual Transaction (NPR)', 'Settled (NPR)', 'Closing Balance (NPR)', 'Above Threshold'],
            rows.map((r) => [
                r.party_type,
                r.code,
                r.name,
                r.pan_number,
                r.taxable_amount_npr,
                r.exempt_or_zero_npr,
                r.vat_amount_npr,
                r.total_transaction_npr,
                r.settled_amount_npr,
                r.closing_balance_npr,
                r.exceeds_threshold ? 'YES' : 'NO',
            ])
        );
    };

    const saveEstimate = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/advance-tax-installments/estimate', {
                method: 'POST',
                body: JSON.stringify({
                    fiscal_year_id: Number(selectedFyId),
                    estimated_annual_profit_npr: Number(estProfit || 0),
                    tax_rate_percent: Number(taxRate || 25),
                }),
            });
            setMessage('Sec 94 Advance Tax targets (40% Poush / 70% Chaitra / 100% Ashad) updated.');
            loadAdvanceTax();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update estimate');
        }
    };

    const submitAdvancePayment = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!payModal) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/advance-tax-installments/${payModal.id}/pay`, {
                method: 'POST',
                body: JSON.stringify({
                    bank_account_id: Number(payForm.bank_account_id),
                    payment_date: payForm.payment_date,
                    amount_npr: Number(payForm.amount_npr),
                    voucher_no: payForm.voucher_no,
                }),
            });
            setPayModal(null);
            setMessage('Advance Tax installment posted (Dr 1250 Advance Income Tax / Cr Bank).');
            loadAdvanceTax();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post installment payment');
        }
    };

    const vat = data?.vat_portal_boxes;

    return (
        <div className="space-y-6">
            <PageHeader
                title="IRD Taxpayer Portal & Annual Tax Compliance"
                subtitle="Exact IRD Schedule-10, e-TDS, Annex 13 (≥ NPR 1,00,000), and Sec 94 Advance Tax (40/70/100%) filing tools."
                actions={
                    <div className="flex flex-wrap items-center gap-2 no-print">
                        {tab === 'monthly' ? (
                            <select value={periodCode} onChange={(e) => setPeriodCode(e.target.value)} className="select select--sm">
                                {periods.map((p) => (
                                    <option key={p.code} value={p.code}>
                                        {p.label}
                                    </option>
                                ))}
                            </select>
                        ) : (
                            <select value={selectedFyId} onChange={(e) => setSelectedFyId(e.target.value)} className="select select--sm">
                                {fiscalYears.map((fy) => (
                                    <option key={fy.id} value={fy.id}>
                                        FY {fy.code}
                                    </option>
                                ))}
                            </select>
                        )}
                        {tab === 'monthly' && (
                            <>
                                <button type="button" onClick={exportEtdsCsv} disabled={!data} className="btn btn--sm">
                                    <Download className="w-3.5 h-3.5" /> e-TDS CSV
                                </button>
                                <button type="button" onClick={copySummary} disabled={!data} className="btn btn--sm">
                                    {copied ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                                    {copied ? 'Copied' : 'Copy Summary'}
                                </button>
                            </>
                        )}
                        {tab === 'annex13' && (
                            <button type="button" onClick={exportAnnex13Csv} disabled={!annex13} className="btn btn--sm">
                                <Download className="w-3.5 h-3.5" /> Export Annex 13 CSV
                            </button>
                        )}
                        <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                            <Printer className="w-3.5 h-3.5" /> Print / Save PDF
                        </button>
                    </div>
                }
            />

            <div className="no-print">
                <Tabs
                    value={tab}
                    onChange={setTab}
                    ariaLabel="IRD Compliance Sections"
                    items={[
                        { key: 'monthly', label: 'Monthly IRD Portal Sheet' },
                        { key: 'annex13', label: 'Annual Annex 13 (Party ≥ 1L)' },
                        { key: 'advance', label: 'Advance Tax (40% / 70% / 100%)' },
                        { key: 'd03', label: 'D-03 Tax Computation & Schedules' },
                        { key: 'guide', label: 'How to File & Tax Rates (Guide)' },
                        { key: 'reminders', label: 'Email Reminders (15th & 20th BS)' },
                    ]}
                />
            </div>

            {tab !== 'monthly' && (
                <p className="text-[13px]">
                    Taxpayer: <strong>{company?.legal_name ?? company?.company_name}</strong> · PAN:{' '}
                    <strong className="font-mono">{company?.pan_number || '—'}</strong>
                </p>
            )}

            {message && <div className="alert alert--good">{message}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            {tab === 'monthly' && data && vat && (
                <>
                    {/* Taxpayer Header */}
                    <section className="card">
                        <div className="flex flex-wrap items-center justify-between gap-2 pb-3 mb-3 border-b border-[var(--line)]">
                            <div className="flex items-center gap-2">
                                <FileCheck2 className="w-4 h-4" />
                                <h2 className="text-[15px] font-semibold">1. Taxpayer & Return Period Header (करदाता विवरण)</h2>
                            </div>
                            <div className="flex gap-1.5">
                                <span className={`pill ${vat.status === 'finalized' ? 'pill--good' : 'pill--warn'}`}>
                                    Schedule 10: {vat.status.toUpperCase()}
                                </span>
                                <span className={`pill ${vat.settlement_status === 'settled' ? 'pill--good' : 'pill--warn'}`}>
                                    Payment: {vat.settlement_status.toUpperCase()}
                                </span>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-[13px]">
                            <div>
                                <div className="muted text-[11.5px]">Taxpayer Legal Name (करदाताको नाम)</div>
                                <div className="bold">{data.taxpayer.legal_name}</div>
                            </div>
                            <div>
                                <div className="muted text-[11.5px]">PAN / VAT Number (स्थायी लेखा नं.)</div>
                                <div className="bold font-mono text-[14px]">{data.taxpayer.pan_number || '—'}</div>
                            </div>
                            <div>
                                <div className="muted text-[11.5px]">Tax Period & FY (कर अवधि / आ.व.)</div>
                                <div className="bold font-mono">
                                    {data.period_info.period_code} ({data.period_info.month_name}) · FY {data.period_info.fiscal_year?.code}
                                </div>
                            </div>
                            <div>
                                <div className="muted text-[11.5px]">Filing Frequency & IRD Due Date</div>
                                <div className="bold font-mono uppercase">
                                    {data.taxpayer.vat_filing_frequency} · Due {vat.due_date}
                                </div>
                            </div>
                        </div>
                        {(vat.ird_submission_no || vat.payment_voucher_no) && (
                            <div className="mt-3 pt-2 border-t border-[var(--line)] text-[12px] font-mono muted">
                                IRD Submission No: {vat.ird_submission_no || '—'} · Voucher: {vat.payment_voucher_no || '—'} · Paid Date: {vat.payment_date || '—'}
                            </div>
                        )}
                    </section>

                    {/* IRD VAT Return (Schedule-10 Portal Mirror) */}
                    <section className="card card--flush">
                        <div className="p-4 border-b border-[var(--line)]">
                            <h2 className="text-[15px] font-semibold">2. VAT Return — Schedule 10 Portal Fields (मू.अ.कर विवरण — अनुसूची १०)</h2>
                            <p className="text-[12.5px] muted">Enter these exact NPR totals into the corresponding boxes on taxpayerportal.ird.gov.np.</p>
                        </div>
                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th className="w-20">Portal Box</th>
                                        <th>IRD Field Description (English / नेपाली)</th>
                                        <th className="r">Transaction Value (NPR)</th>
                                        <th className="r">VAT / Tax Amount (NPR)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td className="font-mono muted">Box 1</td>
                                        <td>Taxable Sales (करयोग्य बिक्री — 13%)</td>
                                        <td className="r font-mono bold">{formatMoney(vat.taxable_sales_npr)}</td>
                                        <td className="r font-mono bold">{formatMoney(vat.output_vat_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 2</td>
                                        <td>Zero-Rated / Export Sales (निकासी तथा शून्य दर बिक्री — 0%)</td>
                                        <td className="r font-mono">{formatMoney(vat.export_sales_npr)}</td>
                                        <td className="r font-mono muted">NPR 0.00</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 3</td>
                                        <td>Tax-Exempt Sales (कर छुट हुने बिक्री)</td>
                                        <td className="r font-mono">{formatMoney(vat.exempt_sales_npr)}</td>
                                        <td className="r font-mono muted">NPR 0.00</td>
                                    </tr>
                                    {Number(vat.reverse_charge_output_vat_npr) !== 0 && (
                                        <tr>
                                            <td className="font-mono muted">Box 3A</td>
                                            <td>Reverse Charge Output VAT Sec 8(2) (स्वयं कर निर्धारण बिक्री कर)</td>
                                            <td className="r font-mono muted">—</td>
                                            <td className="r font-mono">{formatMoney(vat.reverse_charge_output_vat_npr)}</td>
                                        </tr>
                                    )}
                                    <tr className="bg-[var(--bg-2)]">
                                        <td className="font-mono bold">Total A</td>
                                        <td className="bold">Total Sales & Output VAT (जम्मा बिक्री तथा बिक्री कर)</td>
                                        <td className="r font-mono bold">{formatMoney(vat.total_sales_npr)}</td>
                                        <td className="r font-mono bold">{formatMoney(vat.total_output_vat_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 4</td>
                                        <td>Local Taxable Purchases (करयोग्य स्थानीय खरिद — 13%)</td>
                                        <td className="r font-mono bold">{formatMoney(vat.local_taxable_purchases_npr)}</td>
                                        <td className="r font-mono bold">{formatMoney(vat.local_claimable_input_vat_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 5</td>
                                        <td>Taxable Imports (करयोग्य पैठारी)</td>
                                        <td className="r font-mono">{formatMoney(vat.import_taxable_purchases_npr)}</td>
                                        <td className="r font-mono">{formatMoney(vat.import_claimable_input_vat_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 6</td>
                                        <td>Tax-Exempt Purchases / Non-VAT Local Bills (कर छुट खरिद)</td>
                                        <td className="r font-mono">{formatMoney(vat.exempt_purchases_npr)}</td>
                                        <td className="r font-mono muted">NPR 0.00</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 7</td>
                                        <td>Non-Claimable Input VAT (कट्टी नपाउने खरिद कर)</td>
                                        <td className="r font-mono muted">—</td>
                                        <td className="r font-mono">{formatMoney(vat.non_claimable_input_vat_npr)}</td>
                                    </tr>
                                    <tr className="bg-[var(--bg-2)]">
                                        <td className="font-mono bold">Total B</td>
                                        <td className="bold">Total Purchases & Claimable Input VAT (जम्मा खरिद तथा कट्टी पाउने कर)</td>
                                        <td className="r font-mono bold">{formatMoney(vat.total_purchases_npr)}</td>
                                        <td className="r font-mono bold">{formatMoney(vat.total_claimable_input_vat_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 8</td>
                                        <td>Opening VAT Credit Brought Forward (अघिल्लो अवधिबाट सरेको क्रेडिट)</td>
                                        <td className="r font-mono muted">—</td>
                                        <td className="r font-mono">{formatMoney(vat.opening_credit_npr)}</td>
                                    </tr>
                                    <tr className="bg-[var(--bg-2)]">
                                        <td className="font-mono bold">Box 9</td>
                                        <td className="bold">Net VAT Payable to IRD (तिर्नुपर्ने खुद भ्याट रकम)</td>
                                        <td className="r font-mono muted">—</td>
                                        <td className="r font-mono bold text-[15px]">{formatMoney(vat.vat_payable_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-mono muted">Box 10</td>
                                        <td>Excess Credit Carried Forward (आगामी अवधिमा सरेको कर क्रेडिट)</td>
                                        <td className="r font-mono muted">—</td>
                                        <td className="r font-mono">{formatMoney(vat.excess_credit_carried_forward_npr)}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    {/* IRD e-TDS Portal Withholdee Entry Table */}
                    <section className="card card--flush">
                        <div className="p-4 border-b border-[var(--line)]">
                            <h2 className="text-[15px] font-semibold">3. IRD e-TDS Portal Entry Table (ई–टि.डि.एस. दाखिला विवरण)</h2>
                            <p className="text-[12.5px] muted">
                                Exact row-by-row values for the IRD e-TDS Withholdee screen (reversed contractor entries excluded automatically).
                            </p>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>S.N.</th>
                                        <th>Withholdee PAN (प्यान नं.)</th>
                                        <th>Withholdee Name (नाम)</th>
                                        <th>BS Payment Date</th>
                                        <th className="r">Payment Amount (भुक्तानी)</th>
                                        <th className="r">TDS Amount (कट्टी कर)</th>
                                        <th>IRD Revenue Code / Type</th>
                                        <th>Deposit Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.etds_rows.length === 0 ? (
                                        <tr>
                                            <td colSpan={8} className="text-center py-8 muted">
                                                No active e-TDS deductions in BS period {data.vat_period}.
                                            </td>
                                        </tr>
                                    ) : (
                                        data.etds_rows.map((r) => (
                                            <tr key={r.sno}>
                                                <td className="font-mono">{r.sno}</td>
                                                <td className="font-mono bold">{r.withholdee_pan || 'NO PAN'}</td>
                                                <td>
                                                    <div className="bold">{r.withholdee_name}</div>
                                                    <div className="text-[11.5px] muted font-mono">
                                                        {r.source_category} · {r.source_ref}
                                                    </div>
                                                </td>
                                                <td className="font-mono text-[12.5px]">
                                                    <div>{r.payment_date_bs}</div>
                                                    <div className="muted">{r.payment_date_ad}</div>
                                                </td>
                                                <td className="r font-mono">{formatMoney(r.payment_amount_npr)}</td>
                                                <td className="r font-mono bold">{formatMoney(r.tds_amount_npr)}</td>
                                                <td className="text-[12.5px]">{r.tds_type_label}</td>
                                                <td>
                                                    <span className={`pill ${r.deposit_status === 'pending' ? 'pill--warn' : 'pill--good'}`}>
                                                        {r.deposit_status}
                                                        {r.voucher_no ? ` (${r.voucher_no})` : ''}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>

                    {/* IRD Revenue Remittance Voucher Summary */}
                    <section className="card card--flush">
                        <div className="p-4 border-b border-[var(--line)]">
                            <h2 className="text-[15px] font-semibold">4. IRD Revenue Voucher Summary (राजस्व दाखिला सारांश)</h2>
                            <p className="text-[12.5px] muted">Verify each revenue heading and pending cash due before generating IRD payment vouchers.</p>
                        </div>
                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th>Revenue Heading (राजस्व शीर्षक)</th>
                                        <th className="r">Total Assessed</th>
                                        <th className="r">Deposited</th>
                                        <th className="r">Pending Due</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.voucher_summary.map((v, i) => (
                                        <tr key={i}>
                                            <td className="bold text-[13px]">{v.revenue_head}</td>
                                            <td className="r font-mono">{formatMoney(v.total_assessed_npr)}</td>
                                            <td className="r font-mono muted">{formatMoney(v.deposited_npr)}</td>
                                            <td className="r font-mono bold">{formatMoney(v.pending_npr)}</td>
                                            <td>
                                                <span
                                                    className={`pill ${
                                                        v.status === 'settled' || v.status === 'finalized' || v.status === 'clear'
                                                            ? 'pill--good'
                                                            : 'pill--warn'
                                                    }`}
                                                >
                                                    {v.status}
                                                </span>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>

                    {/* Supporting Sales & Purchase Registers */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <section className="card card--flush">
                            <div className="p-4 border-b border-[var(--line)]">
                                <h3 className="text-[14.5px] font-semibold">Annex 9 — Sales Register ({data.sales_register.length})</h3>
                            </div>
                            <div className="table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>BS Date / Inv</th>
                                            <th>Buyer & PAN</th>
                                            <th className="r">Taxable</th>
                                            <th className="r">VAT</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.sales_register.length === 0 ? (
                                            <tr>
                                                <td colSpan={4} className="text-center py-6 muted">
                                                    No posted sales in {data.vat_period}.
                                                </td>
                                            </tr>
                                        ) : (
                                            data.sales_register.map((s) => (
                                                <tr key={s.sno}>
                                                    <td className="font-mono text-[12px]">
                                                        <div>{s.bs_date}</div>
                                                        <div className="muted">{s.invoice_number}</div>
                                                    </td>
                                                    <td className="text-[12.5px]">
                                                        <div className="bold">{s.buyer_name}</div>
                                                        <div className="muted font-mono">PAN: {s.buyer_pan || '—'}</div>
                                                    </td>
                                                    <td className="r font-mono">{formatMoney(s.taxable_sales_npr)}</td>
                                                    <td className="r font-mono bold">{formatMoney(s.output_vat_npr)}</td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        <section className="card card--flush">
                            <div className="p-4 border-b border-[var(--line)]">
                                <h3 className="text-[14.5px] font-semibold">Annex 8 — Purchase Register ({data.purchase_register.length})</h3>
                            </div>
                            <div className="table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>BS Date / Ref</th>
                                            <th>Supplier & PAN</th>
                                            <th className="r">Taxable</th>
                                            <th className="r">Claimable VAT</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.purchase_register.length === 0 ? (
                                            <tr>
                                                <td colSpan={4} className="text-center py-6 muted">
                                                    No posted purchases in {data.vat_period}.
                                                </td>
                                            </tr>
                                        ) : (
                                            data.purchase_register.map((p) => (
                                                <tr key={p.sno}>
                                                    <td className="font-mono text-[12px]">
                                                        <div>{p.bs_date}</div>
                                                        <div className="muted">{p.vendor_invoice_or_customs_no || p.bill_number}</div>
                                                    </td>
                                                    <td className="text-[12.5px]">
                                                        <div className="bold">{p.supplier_name}</div>
                                                        <div className="muted font-mono">PAN: {p.supplier_pan || '—'}</div>
                                                    </td>
                                                    <td className="r font-mono">{formatMoney(p.taxable_purchase_npr)}</td>
                                                    <td className="r font-mono bold">{formatMoney(p.claimable_input_vat_npr)}</td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>

                    {data.taxpayer.disclaimer && (
                        <div className="alert alert--warn text-[12px]">{data.taxpayer.disclaimer}</div>
                    )}
                </>
            )}

            {tab === 'annex13' && annex13 && (
                <div className="space-y-4">
                    <div className="card flex flex-wrap items-end justify-between gap-3 no-print">
                        <div className="text-[13px] pb-1">
                            <strong>Annual Annex 13 (अनुसूची–१३):</strong> Summarizes annual party turnover grouped by PAN for Income Tax D-03 filing.
                        </div>
                        <div>
                            <label className="field-label--sub">Turnover Filter</label>
                            <select value={threshold} onChange={(e) => setThreshold(e.target.value)} className="select select--sm w-auto">
                                <option value="100000">Highlight ≥ NPR 1,00,000 (IRD Annex 13)</option>
                                <option value="0">Show All Parties (threshold NPR 0)</option>
                            </select>
                        </div>
                    </div>

                    {(
                        [
                            ['Customers (Sales Turnover)', annex13.customers],
                            ['Suppliers / Vendors (Purchase Turnover)', annex13.suppliers],
                        ] as [string, Annex13Row[]][]
                    ).map(([title, rows]) => (
                            <section key={title} className="card card--flush">
                                <div className="p-4 border-b border-[var(--line)]">
                                    <h3 className="text-[15px] font-semibold">
                                        {title} ({rows.length})
                                    </h3>
                                </div>
                                <div className="table-wrap">
                                    <table className="table table--stack">
                                        <thead>
                                            <tr>
                                                <th>Party & Code</th>
                                                <th>PAN</th>
                                                <th className="r">Taxable</th>
                                                <th className="r">Exempt/Zero</th>
                                                <th className="r">VAT</th>
                                                <th className="r">Annual Total</th>
                                                <th className="r">Closing Bal.</th>
                                                <th>≥ Threshold</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.length === 0 ? (
                                                <tr>
                                                    <td colSpan={8} className="text-center py-6 muted">
                                                        No transactions recorded in FY {annex13.fiscal_year.code}.
                                                    </td>
                                                </tr>
                                            ) : (
                                                rows.map((r) => (
                                                    <tr key={`${r.party_type}-${r.party_id}`}>
                                                        <td>
                                                            <div className="bold">{r.name}</div>
                                                            <div className="muted font-mono text-[11.5px]">{r.code}</div>
                                                        </td>
                                                        <td className="font-mono">{r.pan_number || 'NO PAN'}</td>
                                                        <td className="r font-mono">{formatMoney(r.taxable_amount_npr)}</td>
                                                        <td className="r font-mono muted">{formatMoney(r.exempt_or_zero_npr)}</td>
                                                        <td className="r font-mono">{formatMoney(r.vat_amount_npr)}</td>
                                                        <td className="r font-mono bold">{formatMoney(r.total_transaction_npr)}</td>
                                                        <td className="r font-mono">{formatMoney(r.closing_balance_npr)}</td>
                                                        <td>
                                                            <span className={`pill ${r.exceeds_threshold ? 'pill--warn' : 'pill--neutral'}`}>
                                                                {r.exceeds_threshold ? 'Report Annex 13' : 'Below 1L'}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                    ))}
                </div>
            )}

            {tab === 'advance' && (
                <div className="space-y-4">
                    <section className="card space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="chead mb-0">
                                <h2>Corporate Advance Income Tax (Sec 94 — 40% Poush / 70% Chaitra / 100% Ashad)</h2>
                                <p>
                                    Current YTD Net Profit in Books: <strong className="font-mono">{formatMoney(ytdProfit)}</strong>
                                </p>
                            </div>
                        </div>
                        {canEstimate && (
                            <form onSubmit={saveEstimate} className="grid grid-cols-1 md:grid-cols-4 gap-3 items-end no-print">
                                <div>
                                    <label className="field-label">Estimated Annual Profit (NPR) *</label>
                                    <input
                                        required
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="e.g. 1200000"
                                        value={estProfit}
                                        onChange={(e) => setEstProfit(e.target.value)}
                                        className="input font-mono w-full"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Corporate Tax Rate % *</label>
                                    <input
                                        required
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="100"
                                        placeholder="25"
                                        value={taxRate}
                                        onChange={(e) => setTaxRate(e.target.value)}
                                        className="input font-mono w-full"
                                    />
                                </div>
                                <button type="submit" className="btn btn--primary">
                                    Recalculate 40 / 70 / 100% Targets
                                </button>
                            </form>
                        )}
                    </section>

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Installment</th>
                                        <th>Due Period / Date</th>
                                        <th className="r">Cumulative %</th>
                                        <th className="r">Target Tax (NPR)</th>
                                        <th className="r">Paid (NPR)</th>
                                        <th>Status & Proof</th>
                                        <th className="r no-print">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {installments.map((inst) => (
                                        <tr key={inst.id}>
                                            <td className="bold">{inst.installment_label}</td>
                                            <td className="font-mono text-[12.5px]">
                                                <div>{inst.due_bs_period}</div>
                                                <div className="muted">{inst.due_date || '—'}</div>
                                            </td>
                                            <td className="r font-mono">{Number(inst.cumulative_target_percent)}%</td>
                                            <td className="r font-mono bold">{formatMoney(inst.cumulative_target_amount_npr)}</td>
                                            <td className="r font-mono">{formatMoney(inst.paid_amount_npr)}</td>
                                            <td>
                                                <span className={`pill ${inst.status === 'paid' ? 'pill--good' : 'pill--warn'}`}>
                                                    {inst.status} {inst.voucher_no ? `(${inst.voucher_no})` : ''}
                                                </span>
                                                <div className="mt-1">
                                                    <AttachmentCell
                                                        entityType="advance_tax_installment"
                                                        entityId={inst.id}
                                                        attachments={inst.attachments}
                                                        canUpload={canPayTax}
                                                        onUploaded={loadAdvanceTax}
                                                    />
                                                </div>
                                            </td>
                                            <td className="r no-print">
                                                {canPayTax && inst.status !== 'paid' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setPayModal(inst);
                                                            setPayForm((p) => ({
                                                                ...p,
                                                                amount_npr: String(Number(inst.cumulative_target_amount_npr || 0)),
                                                                voucher_no: '',
                                                            }));
                                                        }}
                                                        className="btn btn--sm btn--primary"
                                                    >
                                                        Pay Installment
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}

            {tab === 'd03' && d03 && (
                <div className="space-y-4">
                    <div className="alert alert--info text-xs">
                        <strong>{d03.filing_deadlines.form_type}:</strong> Statutory filing deadline (Sec 96):{' '}
                        <strong>{d03.filing_deadlines.sec96_due_bs} BS</strong> ({d03.filing_deadlines.sec96_due_ad} AD). Extendable
                        under Sec 98 up to <strong>{d03.filing_deadlines.sec98_extended_bs} BS</strong> ({d03.filing_deadlines.sec98_extended_ad} AD);
                        unpaid tax attracts 15% p.a. interest under Sec 119.
                    </div>

                    {canEstimate && (
                        <div className="card space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="chead mb-0">
                                    <h2>D-03 Tax Computation Inputs — FY {d03.fiscal_year.code}</h2>
                                    <p>Configure Sec 11 IT export concession, Sec 12 donations, Sec 17/18 R&amp;D, Sec 20 losses, and Sec 21 adjustments.</p>
                                </div>
                                {d03.saved_record && (
                                    <span className={`pill ${d03.saved_record.status === 'finalized' ? 'pill--good' : 'pill--warn'}`}>
                                        {d03.saved_record.status.toUpperCase()}
                                        {d03.saved_record.provision_journal_entry
                                            ? ` · JE ${d03.saved_record.provision_journal_entry.entry_number}`
                                            : ''}
                                    </span>
                                )}
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs">
                                <div>
                                    <label className="field-label">Corporate Tax Rate (%)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="25"
                                        value={d03Form.corporate_tax_rate_percent}
                                        onChange={(e) => setD03Form({ ...d03Form, corporate_tax_rate_percent: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">IT Export Concession (% Sec 11)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="0"
                                        value={d03Form.it_export_concession_percent}
                                        onChange={(e) => setD03Form({ ...d03Form, it_export_concession_percent: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                    <p className="text-[11px] muted mt-1">
                                        Only if you export IT services: enter{' '}
                                        {Number(d03.tax_calculation.it_export_concession_allowed_percent)}% for this year. Otherwise 0.
                                    </p>
                                </div>
                                <div>
                                    <label className="field-label">Brought-Forward Loss (Sec 20)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.brought_forward_loss_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, brought_forward_loss_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Other Disallowed Exp. (Sec 21)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.other_disallowed_expenses_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, other_disallowed_expenses_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Tax-Exempt Income</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.tax_exempt_income_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, tax_exempt_income_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Pollution Control (Sec 17)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.pollution_control_expense_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, pollution_control_expense_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">R&amp;D Expense (Sec 18)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.rd_expense_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, rd_expense_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Approved Donations (Sec 12)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={d03Form.donation_amount_npr}
                                        onChange={(e) => setD03Form({ ...d03Form, donation_amount_npr: e.target.value })}
                                        className="input input--sm w-full font-mono text-right"
                                    />
                                </div>
                            </div>
                            {sec17And18Claimed > Number(d03?.add_backs.gl_pollution_rd_5240_added_back_npr ?? 0) && (
                                <div className="alert alert--warn text-[12.5px]">
                                    Pollution and R&amp;D add up to {formatMoney(sec17And18Claimed)}, but account 5240 holds{' '}
                                    {formatMoney(d03?.add_backs.gl_pollution_rd_5240_added_back_npr ?? 0)}. The rest is already an expense in your
                                    profit, so it is deducted twice unless you add it back under Other Disallowed Exp. Account 5240 covers both, so
                                    take the R&amp;D part out of Pollution.
                                </div>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                                <label className="inline-flex items-center gap-2 text-xs font-medium">
                                    <input
                                        type="checkbox"
                                        checked={d03Form.accelerated_depreciation_eligible}
                                        onChange={(e) =>
                                            setD03Form({ ...d03Form, accelerated_depreciation_eligible: e.target.checked })
                                        }
                                    />
                                    Special Industry +1/3 Accelerated Depreciation
                                </label>
                                <div className="flex flex-wrap items-center gap-2">
                                    <button type="button" onClick={() => saveD03(false, false)} className="btn btn--sm">
                                        Save &amp; Recalculate D-03
                                    </button>
                                    {d03.saved_record?.status !== 'finalized' && (
                                        <button
                                            type="button"
                                            onClick={() => saveD03(true, true)}
                                            className="btn btn--sm btn--primary"
                                        >
                                            Finalize &amp; Post Tax Provision (5300/2410)
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Statement of Corporate Income Tax Computation (Form D-03)</h2>
                                <p>FY {d03.fiscal_year.code} — Reconciles Accounting Profit to Taxable Income and Net Tax Payable.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th>Particulars (ITA 2058 Section)</th>
                                        <th className="r">Amount (NPR)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td className="font-semibold">Accounting Net Profit / (Loss) Before Tax (P&amp;L)</td>
                                        <td className="r font-mono font-semibold">
                                            {formatMoney(d03.accounting_summary.accounting_net_profit_before_tax_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Add: Accounting Depreciation (5200 — Disallowed Sec 21)</td>
                                        <td className="r font-mono">{formatMoney(d03.add_backs.accounting_depreciation_5200_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Add: Sec 21 Non-Deductible Reimbursements / Director Payments</td>
                                        <td className="r font-mono">{formatMoney(d03.add_backs.sec21_reimbursement_disallowed_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Add: Sec 21(2) Cash Vendor Disbursements &gt;{' '}
                                            {formatMoney(d03.statutory_limits.sec21_cash_payment_limit_npr)}
                                        </td>
                                        <td className="r font-mono">{formatMoney(d03.add_backs.sec21_cash_vendor_payments_over_25k_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Add: GL Repairs (5210), Donations (5230), Pollution/R&amp;D (5240) for statutory capping</td>
                                        <td className="r font-mono">
                                            {formatMoney(
                                                Number(d03.add_backs.gl_repairs_5210_added_back_npr) +
                                                    Number(d03.add_backs.gl_donations_5230_added_back_npr) +
                                                    Number(d03.add_backs.gl_pollution_rd_5240_added_back_npr)
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Add: Other Disallowed Expenses &amp; Schedule 2 Balancing Charge</td>
                                        <td className="r font-mono">
                                            {formatMoney(
                                                Number(d03.add_backs.other_disallowed_expenses_npr) +
                                                    Number(d03.add_backs.balancing_charge_income_npr)
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Less: ITA Schedule 2 Tax Pool Depreciation (Pools A–E)</td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.deductions.schedule2_tax_depreciation_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Less: Sec 16 Allowable Repairs (7% Cap; Excess Capitalized:{' '}
                                            {formatMoney(d03.deductions.sec16_excess_repair_capitalized_npr)})
                                        </td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.deductions.sec16_allowable_repairs_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Less: Sec 17/18 Pollution &amp; R&amp;D (50% ATI Cap:{' '}
                                            {formatMoney(d03.deductions.sec17_18_50pct_cap_npr)})
                                        </td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.deductions.sec17_18_allowable_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Adjusted Taxable Income (ATI)</td>
                                        <td className="r font-mono font-semibold">
                                            {formatMoney(d03.deductions.adjusted_taxable_income_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Less: Sec 12 Donations (Cap lower of 5% ATI or{' '}
                                            {formatMoney(d03.statutory_limits.sec12_donation_fixed_cap_npr)}:{' '}
                                            {formatMoney(d03.deductions.sec12_donation_cap_npr)})
                                        </td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.deductions.sec12_donation_allowable_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Less: Sec 20 Brought-Forward Business Loss (Carried Forward:{' '}
                                            {formatMoney(d03.deductions.sec20_loss_carried_forward_npr)})
                                        </td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.deductions.sec20_loss_offset_applied_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="font-bold">Net Taxable Income</td>
                                        <td className="r font-mono font-bold">
                                            {formatMoney(d03.tax_calculation.net_taxable_income_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Domestic Tax ({formatMoney(d03.tax_calculation.domestic_taxable_income_npr)} @{' '}
                                            {d03.tax_calculation.corporate_tax_rate_percent}%)
                                        </td>
                                        <td className="r font-mono">{formatMoney(d03.tax_calculation.domestic_tax_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            IT Export Tax ({formatMoney(d03.tax_calculation.export_taxable_income_npr)} @{' '}
                                            {d03.tax_calculation.effective_export_tax_rate_percent}% after{' '}
                                            {d03.tax_calculation.it_export_concession_percent}% Sec 11 concession)
                                        </td>
                                        <td className="r font-mono">{formatMoney(d03.tax_calculation.export_tax_npr)}</td>
                                    </tr>
                                    <tr>
                                        <td className="font-bold">Total Income Tax Liability</td>
                                        <td className="r font-mono font-bold">
                                            {formatMoney(d03.tax_calculation.total_tax_liability_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">Less: Sec 94 Advance Tax Paid (Account 1250)</td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.tax_credits.sec94_advance_tax_paid_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="muted pl-6">
                                            Less: Verified TDS Receivable (Account 1210 · Unverified Pending:{' '}
                                            {formatMoney(d03.tax_credits.tds_receivable_pending_npr)})
                                        </td>
                                        <td className="r font-mono text-emerald-700">
                                            - {formatMoney(d03.tax_credits.tds_receivable_verified_npr)}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="font-bold text-[15px]">
                                            {Number(d03.tax_credits.excess_credit_refundable_npr) > 0
                                                ? 'Excess Tax Credit / Refundable'
                                                : 'Net Corporate Tax Payable (Balance Tax)'}
                                        </td>
                                        <td className="r font-mono font-bold text-[15px]">
                                            NPR{' '}
                                            {Number(d03.tax_credits.excess_credit_refundable_npr) > 0
                                                ? formatMoney(d03.tax_credits.excess_credit_refundable_npr)
                                                : formatMoney(d03.tax_credits.net_tax_payable_npr)}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}

            {tab === 'guide' && (
                <div className="space-y-6">
                    <div className="alert alert--info text-xs leading-relaxed">
                        <strong>How to File in IRD Taxpayer Portal (taxpayerportal.ird.gov.np):</strong> Use this ERP as your single
                        source of truth—every VAT Schedule-10 box, e-TDS withholdee row, Annex 13 CSV, Advance Tax voucher, and D-03
                        adjustment maps directly to the official IRD portal screens below.
                    </div>

                    <section className="card space-y-4">
                        <div className="chead mb-0">
                            <h2>Step-by-Step IRD Filing Workflows Using This System</h2>
                            <p>Follow these 5 workflows in order so your portal returns match your General Ledger to the paisa.</p>
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 text-xs">
                            <div className="p-4 rounded-xl space-y-2" style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}>
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="text-[14px] font-bold">1. Monthly VAT Return (Schedule-10)</h3>
                                    <span className="pill pill--warn">Due: 25th Next BS Month</span>
                                </div>
                                <ol className="list-decimal pl-4 space-y-1 text-[var(--ink-2)]">
                                    <li>
                                        Open <strong>Monthly IRD Portal Sheet</strong> (or <strong>VAT Schedules 7–10</strong>) and select the BS month.
                                    </li>
                                    <li>
                                        Verify <strong>Annex 9 (Sales)</strong> and <strong>Annex 8 (Purchases + VAT-invoiced Reimbursements)</strong>.
                                    </li>
                                    <li>
                                        On <code>taxpayerportal.ird.gov.np</code> → <strong>VAT → VAT Return Entry</strong>, enter PAN &amp; period to generate a Submission No.
                                    </li>
                                    <li>
                                        Copy the exact 8 boxes from <strong>Section 2 (Schedule-10 Summary)</strong> into the IRD form.
                                    </li>
                                    <li>
                                        If VAT Payable &gt; 0, pay E-Voucher under <strong>33114 (Services)</strong> or <strong>33113 (Goods)</strong> via ConnectIPS/Bank, then finalize &amp; upload receipt in <strong>VAT Schedules (7–10)</strong>.
                                    </li>
                                </ol>
                                <button type="button" onClick={() => setTab('monthly')} className="btn btn--sm">
                                    Open Monthly IRD Portal Sheet
                                </button>
                            </div>

                            <div className="p-4 rounded-xl space-y-2" style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}>
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="text-[14px] font-bold">2. Monthly e-TDS Processing &amp; Submission</h3>
                                    <span className="pill pill--warn">Due: 25th Next BS Month</span>
                                </div>
                                <ol className="list-decimal pl-4 space-y-1 text-[var(--ink-2)]">
                                    <li>
                                        In <strong>Monthly IRD Portal Sheet → Section 3</strong>, click <strong>e-TDS CSV</strong> to export Salary (<code>11211</code> 1% SST, <code>11112</code> Remuneration) and Vendor/Reimbursement TDS (under the actual vendor&apos;s PAN).
                                    </li>
                                    <li>
                                        On IRD Portal → <strong>E-TDS → Withholdee Entry</strong>, enter each payee PAN, BS date, gross payment, TDS amount, and section/head.
                                    </li>
                                    <li>
                                        Generate E-TDS Payment Voucher(s) per revenue head, pay via Bank/ConnectIPS, link voucher # in IRD e-TDS, and submit/verify.
                                    </li>
                                    <li>
                                        Record the IRD Voucher # in <strong>Payroll &amp; Settlements → Tax &amp; e-TDS</strong> (Salary) and <strong>Payments &amp; TDS</strong> (Vendors) to clear Dashboard alerts.
                                    </li>
                                </ol>
                                <button type="button" onClick={() => setTab('monthly')} className="btn btn--sm">
                                    Open e-TDS Export Table
                                </button>
                            </div>

                            <div className="p-4 rounded-xl space-y-2" style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}>
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="text-[14px] font-bold">3. Foreign Vendor Tax Settlement (Sec 88A + Reverse Charge VAT)</h3>
                                    <span className="pill pill--info">AWS / GCP / SaaS</span>
                                </div>
                                <ol className="list-decimal pl-4 space-y-1 text-[var(--ink-2)]">
                                    <li>
                                        Record foreign SaaS/cloud/consulting bills in <strong>Purchases &amp; Expenses</strong> as <strong>Foreign SaaS / Reverse Charge</strong> using <code>TDS-FOREIGN-SAAS-15 (15% Sec 88A)</code>.
                                    </li>
                                    <li>
                                        The ERP auto-books <strong>13% Reverse Charge Output VAT (2210)</strong>, claimable <strong>Input VAT (1200)</strong>, and <strong>15% Non-Resident TDS (2220)</strong>.
                                    </li>
                                    <li>
                                        Report Reverse Charge VAT in monthly <strong>Schedule-10</strong> and deposit the <strong>15% Sec 88A TDS</strong> via <strong>E-TDS</strong> by the 25th of the next BS month before bank SWIFT remittance.
                                    </li>
                                    <li>
                                        Settle the TDS entry in <strong>Payments &amp; TDS</strong> with your IRD voucher #.
                                    </li>
                                </ol>
                            </div>

                            <div className="p-4 rounded-xl space-y-2" style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}>
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="text-[14px] font-bold">4. Sec 94 Advance Income Tax (40% / 70% / 100%)</h3>
                                    <span className="pill pill--info">Poush / Chaitra / Ashadh</span>
                                </div>
                                <ol className="list-decimal pl-4 space-y-1 text-[var(--ink-2)]">
                                    <li>
                                        Open the <strong>Advance Tax</strong> tab, enter estimated annual profit &amp; effective corporate tax rate, and save.
                                    </li>
                                    <li>
                                        On IRD Portal → <strong>E-Payment / Tax Voucher</strong>, generate an Advance Income Tax voucher under Corporate Income Tax head and pay via Bank/ConnectIPS.
                                    </li>
                                    <li>
                                        Click <strong>Pay Installment</strong> in the ERP to post <code>Dr 1250 / Cr Bank</code> and attach the voucher PDF—it automatically credits into Form D-03.
                                    </li>
                                </ol>
                                <button type="button" onClick={() => setTab('advance')} className="btn btn--sm">
                                    Open Advance Tax Tab
                                </button>
                            </div>

                            <div className="p-4 rounded-xl space-y-2 lg:col-span-2" style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}>
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="text-[14px] font-bold">5. Annual Income Tax Return (Form D-03) &amp; Annex 13</h3>
                                    <span className="pill pill--good">Due: Ashwin End (Sec 96) · Ext: Poush End (Sec 98)</span>
                                </div>
                                <ol className="list-decimal pl-4 space-y-1 text-[var(--ink-2)]">
                                    <li>
                                        <strong>Pre-Filing Audit Checks:</strong> Finalize all monthly statements in <strong>Bank Reconciliation (BRS)</strong> (zero unexplained credits), post annual book depreciation in <strong>Fixed Assets &amp; Depr.</strong>, and verify all <strong>1210 TDS Receivable</strong> certificates in <strong>Payments &amp; TDS</strong>.
                                    </li>
                                    <li>
                                        Open <strong>D-03 Tax Computation &amp; Schedules</strong> → review Sec 21 add-backs, Schedule 2 Pool Depreciation, Sec 16 (7%) Repairs, Sec 11 IT Export Concession, and <code>1250</code>/<code>1210</code> tax credits → click <strong>Finalize &amp; Post Tax Provision (5300/2410)</strong>.
                                    </li>
                                    <li>
                                        Open <strong>Annual Annex 13</strong> → export CSV of all customers &amp; suppliers (highlighting ≥ NPR 1,00,000).
                                    </li>
                                    <li>
                                        On <code>taxpayerportal.ird.gov.np</code> → <strong>Income Tax → D-03 Return Entry</strong>, enter P&amp;L, Balance Sheet, Schedule-2 Depreciation &amp; D-03 tax figures, attach/enter Annex 13, pay balance tax due, and self-verify.
                                    </li>
                                </ol>
                                <div className="flex flex-wrap gap-2">
                                    <button type="button" onClick={() => setTab('d03')} className="btn btn--sm btn--primary">
                                        Open D-03 Tax Computation
                                    </button>
                                    <button type="button" onClick={() => setTab('annex13')} className="btn btn--sm">
                                        Open Annual Annex 13
                                    </button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <section className="card card--flush">
                            <div className="card__head">
                                <div>
                                    <h2>Live Individual Salary Tax Slabs (Selected FY)</h2>
                                    <p>
                                        FY 2083/84 uses the merged 5-tier Finance Act slabs (1%–29%); FY 2082/83 uses 6-tier slabs (1%–39%).
                                        Editable in Employees &amp; Contracts.
                                    </p>
                                </div>
                            </div>
                            <div className="table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>Slab</th>
                                            <th className="r">From (NPR)</th>
                                            <th className="r">To (NPR)</th>
                                            <th className="r">Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {guideSlabs.map((s) => (
                                            <tr key={s.id}>
                                                <td>
                                                    <div className="font-medium">{s.slab_name}</div>
                                                    {s.is_sst_slab && <span className="pill pill--info">1% SST (Waived if SSF)</span>}
                                                </td>
                                                <td className="r font-mono">{formatMoney(s.min_amount)}</td>
                                                <td className="r font-mono">{s.max_amount ? formatMoney(s.max_amount) : 'Above'}</td>
                                                <td className="r font-mono font-bold">{Number(s.rate_percent)}%</td>
                                            </tr>
                                        ))}
                                        {guideSlabs.length === 0 && (
                                            <tr>
                                                <td colSpan={4} className="text-center py-4 muted">
                                                    Select a fiscal year or ensure payroll view permission.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        <section className="card card--flush">
                            <div className="card__head">
                                <div>
                                    <h2>Configured Nepal TDS &amp; VAT Rates (Live DB)</h2>
                                    <p>Active rates from VAT &amp; TDS Rates configuration.</p>
                                </div>
                            </div>
                            <div className="table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>Code &amp; Name</th>
                                            <th>Section</th>
                                            <th className="r">Threshold</th>
                                            <th className="r">Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {guideVat.map((v) => (
                                            <tr key={`vat-${v.id}`}>
                                                <td>
                                                    <span className="font-mono text-xs">{v.code}</span> — {v.name}
                                                </td>
                                                <td className="muted">VAT Act 2052</td>
                                                <td className="r font-mono">0.00</td>
                                                <td className="r font-mono font-bold">{Number(v.rate)}%</td>
                                            </tr>
                                        ))}
                                        {guideTds.map((t) => (
                                            <tr key={`tds-${t.id}`}>
                                                <td>
                                                    <span className="font-mono text-xs">{t.code}</span> — {t.name}
                                                </td>
                                                <td className="muted">{t.section_ref}</td>
                                                <td className="r font-mono">{formatMoney(t.threshold_amount)}</td>
                                                <td className="r font-mono font-bold">{Number(t.rate)}%</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Nepal Corporate Tax, Pool Depreciation &amp; Statutory Thresholds (ITA 2058 / VAT Act 2052)</h2>
                                <p>Built-in statutory compliance rules enforced across your ERP.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th>Rule / Head</th>
                                        <th>Statutory Reference</th>
                                        <th>Rate / Limit</th>
                                        <th>Where Enforced in ERP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td className="font-semibold">Standard Pvt. Ltd. Corporate Tax</td>
                                        <td className="muted">ITA Schedule 1</td>
                                        <td className="font-mono font-bold">25%</td>
                                        <td>D-03 Tax Computation tab (configurable)</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">IT / Software Export Tax Concession</td>
                                        <td className="muted">ITA Sec 11 &amp; Finance Act</td>
                                        <td className="font-mono font-bold">50%–75% Exemption</td>
                                        <td>D-03 Tax Computation (auto-splits export revenue share)</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Pool Depreciation (Pools A / B / C / D / E)</td>
                                        <td className="muted">ITA Sec 19 &amp; Schedule 2</td>
                                        <td className="font-mono">5% / 25% / 20% / 15% / SLM (3/3, 2/3, 1/3)</td>
                                        <td>Fixed Assets &amp; Depr. → Schedule 2 tab</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Repair &amp; Maintenance Ceiling</td>
                                        <td className="muted">ITA Sec 16(2)</td>
                                        <td className="font-mono font-bold">7% of Pool Dep. Base</td>
                                        <td>Fixed Assets Schedule 2 &amp; D-03 (excess capitalized)</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Vendor PAN / Cash Deduction Limits</td>
                                        <td className="muted">ITA Sec 21(1)(d2) &amp; 21(2)</td>
                                        <td className="font-mono font-bold">
                                            PAN &gt; 2,000 · Cash &le; 25,000 (50,000 before FY 2083/84)
                                        </td>
                                        <td>Reimbursements, Director Payments, Vendor Payments &amp; D-03</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Abbreviated Tax Invoice Limit</td>
                                        <td className="muted">VAT Rules 2053 Rule 18</td>
                                        <td className="font-mono font-bold">Max NPR 10,000 (No ITC)</td>
                                        <td>Reimbursements &amp; Director Payments (ITC blocked automatically)</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Approved Donations Cap</td>
                                        <td className="muted">ITA Sec 12</td>
                                        <td className="font-mono font-bold">
                                            Lower of 5% ATI or NPR 3,00,000 (1,00,000 before FY 2083/84)
                                        </td>
                                        <td>D-03 Tax Computation</td>
                                    </tr>
                                    <tr>
                                        <td className="font-semibold">Document Retention Window</td>
                                        <td className="muted">ITA Sec 81 / VAT Rule 23</td>
                                        <td className="font-mono font-bold">5 Yrs (Income Tax) / 6 Yrs (VAT)</td>
                                        <td>Attachments archive on Invoices, BRS, Returns, Reimbursements</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}

            {tab === 'reminders' && remindersData && (
                <div className="space-y-6">
                    <div className="alert alert--info text-xs leading-relaxed">
                        <strong>Automatic BS Reminder Schedule:</strong> Runs daily at <strong>08:30 NPT</strong> via Laravel Scheduler (
                        <code>ird:send-filing-reminders</code>) and automatically sends emails on BS day{' '}
                        <strong>{remindersData.settings.ird_reminder_bs_days.join(' & ')}</strong> of each due month (10 days and 5 days
                        before the 25th statutory VAT &amp; e-TDS deadline). Configure recipients &amp; BS days in{' '}
                        <strong>Company Settings</strong>.
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div className="card space-y-3">
                            <div className="flex items-center justify-between">
                                <div className="chead mb-0">
                                    <h2>Upcoming 25th Deadline Preview</h2>
                                    <p>
                                        For {remindersData.preview_summary.today_bs} BS ({remindersData.preview_summary.today_ad})
                                    </p>
                                </div>
                                <span
                                    className={`pill ${
                                        remindersData.preview_summary.has_pending_filings ? 'pill--warn' : 'pill--good'
                                    }`}
                                >
                                    {remindersData.preview_summary.has_pending_filings ? 'Filings Pending' : 'All Clear'}
                                </span>
                            </div>

                            <div className="p-3 rounded-xl space-y-1.5 text-sm" style={{ background: 'var(--card-2)' }}>
                                <div className="flex justify-between">
                                    <span className="muted">Return Period Due</span>
                                    <strong className="font-mono">
                                        {remindersData.preview_summary.due_period_label} (
                                        {remindersData.preview_summary.due_period_code})
                                    </strong>
                                </div>
                                <div className="flex justify-between">
                                    <span className="muted">Statutory Deadline</span>
                                    <strong className="font-mono">
                                        {remindersData.preview_summary.due_date_bs} BS ({remindersData.preview_summary.days_remaining}{' '}
                                        day(s) left)
                                    </strong>
                                </div>
                                {remindersData.preview_summary.vat_summary && (
                                    <div className="flex justify-between">
                                        <span className="muted">
                                            VAT Schedule-10 ({remindersData.preview_summary.vat_summary.status.toUpperCase()})
                                        </span>
                                        <span className="font-mono font-semibold">
                                            Payable: {formatMoney(remindersData.preview_summary.vat_summary.vat_payable_npr)}
                                        </span>
                                    </div>
                                )}
                                {remindersData.preview_summary.pending_remittances.map((r, i) => (
                                    <div key={i} className="flex justify-between text-xs text-amber-700">
                                        <span>{r.head}</span>
                                        <span className="font-mono font-semibold">Pending: {formatMoney(r.pending_npr)}</span>
                                    </div>
                                ))}
                                {remindersData.preview_summary.other_due_filings.map((o, i) => (
                                    <div key={i} className="text-xs text-sky-700 font-medium pt-1">
                                        • {o}
                                    </div>
                                ))}
                            </div>

                            <div className="text-xs">
                                <div className="font-semibold mb-1">
                                    Active Recipients ({remindersData.resolved_recipients.length}):
                                </div>
                                <div className="flex flex-wrap gap-1.5">
                                    {remindersData.resolved_recipients.map((em) => (
                                        <span key={em} className="pill pill--plain font-mono">
                                            {em}
                                        </span>
                                    ))}
                                    {remindersData.resolved_recipients.length === 0 && (
                                        <span className="text-rose-600 font-semibold">
                                            No recipients configured — check Company Settings.
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>

                        {canEstimate && (
                            <div className="card space-y-3">
                                <div className="chead mb-0">
                                    <h2>Send Test / Immediate Reminder Email</h2>
                                    <p>Preview a specific BS date (e.g. Mangsir 15 or Mangsir 20) and send immediately.</p>
                                </div>
                                <div>
                                    <label className="field-label">Target Date (BS / AD Preview)</label>
                                    <DualDateInput
                                        value={testDate}
                                        onChange={(val) => {
                                            setTestDate(val);
                                            loadReminders(val);
                                        }}
                                        ariaLabel="Reminder target date"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">
                                        Override Recipient Emails (optional — leave blank to use Admin/Accountant + Company Settings list)
                                    </label>
                                    <input
                                        value={overrideEmails}
                                        onChange={(e) => setOverrideEmails(e.target.value)}
                                        placeholder="you@company.com.np, ca@firm.com.np"
                                        className="input w-full"
                                    />
                                </div>
                                <button
                                    type="button"
                                    disabled={sendingReminder}
                                    onClick={sendReminderNow}
                                    className="btn btn--primary"
                                >
                                    <Mail className="w-4 h-4" />
                                    {sendingReminder ? 'Sending…' : 'Send Reminder Email Now'}
                                </button>
                            </div>
                        )}
                    </div>

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Sent IRD Reminder History</h2>
                                <p>Deduplicated log of scheduled (15th/20th BS) and manual reminder dispatches.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Type</th>
                                        <th>Return Period</th>
                                        <th>BS Trigger Date</th>
                                        <th>Recipients</th>
                                        <th>Status</th>
                                        <th>Note</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {remindersData.logs.map((l) => (
                                        <tr key={l.id}>
                                            <td className="font-mono text-xs">{l.reminder_type}</td>
                                            <td className="font-mono font-semibold">{l.bs_period}</td>
                                            <td className="font-mono">{l.bs_trigger_date} BS</td>
                                            <td className="text-xs font-mono">{l.recipient_emails.join(', ')}</td>
                                            <td>
                                                <span
                                                    className={`pill ${
                                                        l.status === 'sent'
                                                            ? 'pill--good'
                                                            : l.status === 'skipped'
                                                              ? 'pill--warn'
                                                              : 'pill--bad'
                                                    }`}
                                                >
                                                    {l.status}
                                                </span>
                                            </td>
                                            <td className="text-xs muted">{l.error_message ?? 'Delivered'}</td>
                                        </tr>
                                    ))}
                                    {remindersData.logs.length === 0 && (
                                        <tr>
                                            <td colSpan={6} className="text-center py-6 muted">
                                                No reminders dispatched yet.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}

            {payModal && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <form onSubmit={submitAdvancePayment} className="card max-w-md w-full space-y-4">
                        <div className="flex items-center justify-between">
                            <h3 className="text-[16px] font-semibold">Pay {payModal.installment_label}</h3>
                            <button type="button" onClick={() => setPayModal(null)} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                        <div className="space-y-3">
                            <div>
                                <label className="field-label">Payment Bank / Cash Account *</label>
                                <select
                                    required
                                    value={payForm.bank_account_id}
                                    onChange={(e) => setPayForm({ ...payForm, bank_account_id: e.target.value })}
                                    className="select w-full"
                                >
                                    <option value="">Select Bank Account</option>
                                    {banks.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.account_name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="field-label">Payment Date (BS / AD) *</label>
                                <DualDateInput value={payForm.payment_date} onChange={(v) => setPayForm({ ...payForm, payment_date: v })} />
                            </div>
                            <div>
                                <label className="field-label">Amount (NPR) *</label>
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    placeholder="e.g. 50000.00"
                                    value={payForm.amount_npr}
                                    onChange={(e) => setPayForm({ ...payForm, amount_npr: e.target.value })}
                                    className="input font-mono w-full"
                                />
                            </div>
                            <div>
                                <label className="field-label">IRD Advance Tax Voucher No. *</label>
                                <input
                                    required
                                    placeholder="e.g. ADV-2083-001"
                                    value={payForm.voucher_no}
                                    onChange={(e) => setPayForm({ ...payForm, voucher_no: e.target.value })}
                                    className="input font-mono w-full"
                                />
                            </div>
                        </div>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setPayModal(null)} className="btn">
                                Cancel
                            </button>
                            <button type="submit" className="btn btn--primary">
                                Post Advance Tax Payment
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
