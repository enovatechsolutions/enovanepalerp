import { useEffect, useState } from 'react';
import { Download } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { companyFileTag, downloadCsv } from '../lib/csv';
import { availableVatPeriod, currentVatPeriod, VatPeriodOption, vatPeriodOptions } from '../lib/vatPeriods';
import { AttachmentRecord, BankAccount, FiscalYear } from '../types';

interface Schedule9Row {
    sno: number;
    doc_type: string;
    bs_date: string;
    ad_date: string;
    invoice_number: string;
    buyer_name: string;
    buyer_pan: string | null;
    total_sales_npr: string;
    exempt_sales_npr: string;
    zero_rated_export_npr: string;
    taxable_sales_npr: string;
    output_vat_npr: string;
    remarks: string;
}

interface Schedule8Row {
    sno: number;
    doc_type: string;
    bs_date: string;
    ad_date: string;
    bill_number: string;
    vendor_invoice_or_customs_no: string;
    supplier_name: string;
    supplier_pan: string | null;
    total_purchase_npr: string;
    exempt_purchase_npr: string;
    taxable_purchase_npr: string;
    total_input_vat_npr: string;
    claimable_input_vat_npr: string;
    non_claimable_input_vat_npr: string;
    remarks: string;
}

export function VatReportsPage() {
    const { company, hasPermission } = useAuth();
    const canFinalize = hasPermission('vat_reports.finalize');

    const [periodCode, setPeriodCode] = useState(() => currentVatPeriod());
    const [periods, setPeriods] = useState<VatPeriodOption[]>([]);
    const [tab, setTab] = useState<'s7_10' | 's9' | 's8'>('s7_10');
    const [s9, setS9] = useState<{ rows: Schedule9Row[]; totals: Record<string, string> } | null>(null);
    const [s8, setS8] = useState<{ rows: Schedule8Row[]; totals: Record<string, string> } | null>(null);
    const [s710, setS710] = useState<{
        taxpayer: { legal_name: string; pan_number: string; vat_number: string; ird_office_name: string };
        schedule_7: Record<string, string>;
        schedule_10: {
            vat_return_id: number | null;
            taxable_sales_npr: string;
            export_sales_npr: string;
            exempt_sales_npr: string;
            taxable_purchases_npr: string;
            exempt_purchases_npr: string;
            due_date: string;
            status: string;
            settlement_status: string;
            ird_submission_no: string | null;
            payment_voucher_no: string | null;
            payment_date: string | null;
            settlement_journal_entry_number: string | null;
            attachments: AttachmentRecord[];
            disclaimer: string | null;
        };
    } | null>(null);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [irdSubNo, setIrdSubNo] = useState('');
    const [editingRef, setEditingRef] = useState(false);
    const [refForm, setRefForm] = useState({ ird_submission_no: '', payment_voucher_no: '' });
    const [settleForm, setSettleForm] = useState({
        bank_account_id: '',
        payment_date: new Date().toISOString().slice(0, 10),
        ird_submission_no: '',
        payment_voucher_no: '',
    });
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        apiRequest<{ data: BankAccount[] }>('/bank-accounts')
            .then((r) => {
                const npr = r.data.filter((b) => b.currency_code === 'NPR');
                setBanks(npr);
                if (npr[0]) {
                    setSettleForm((f) => ({ ...f, bank_account_id: String(npr[0].id) }));
                }
            })
            .catch(() => {});
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years').then((res) => {
            const options = vatPeriodOptions(res.data);
            setPeriods(options);
            setPeriodCode((wanted) => availableVatPeriod(wanted, options));
        });
    }, []);

    const loadReports = () => {
        setError(null);
        apiRequest<{ data: typeof s9 }>(`/vat-reports/schedule-9?vat_period=${periodCode}`).then((r) => setS9(r.data)).catch(() => {});
        apiRequest<{ data: typeof s8 }>(`/vat-reports/schedule-8?vat_period=${periodCode}`).then((r) => setS8(r.data)).catch(() => {});
        apiRequest<{ data: typeof s710 }>(`/vat-reports/schedule-7-10?vat_period=${periodCode}`).then((r) => setS710(r.data)).catch((e) => {
            setError(e instanceof ApiError ? e.message : 'Unable to load VAT return');
        });
    };

    useEffect(() => {
        setEditingRef(false);
        loadReports();
    }, [periodCode]);

    const finalizeReturn = async () => {
        if (!window.confirm(`Finalize Schedule 10 for ${periodCode} BS? This locks the VAT period from further VAT postings.`)) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/vat-reports/finalize', {
                method: 'POST',
                body: JSON.stringify({ vat_period: periodCode, ird_submission_no: irdSubNo || null }),
            });
            setMessage(`Schedule 10 finalized for ${periodCode}.`);
            loadReports();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to finalize return');
        }
    };

    const settleVat = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/vat-reports/settle', {
                method: 'POST',
                body: JSON.stringify({
                    vat_period: periodCode,
                    payment_date: settleForm.payment_date,
                    bank_account_id: settleForm.bank_account_id ? Number(settleForm.bank_account_id) : null,
                    ird_submission_no: settleForm.ird_submission_no || null,
                    payment_voucher_no: settleForm.payment_voucher_no || null,
                }),
            });
            setMessage(`VAT return ${periodCode} settled in GL (2200 & 1200 cleared).`);
            loadReports();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to settle VAT return');
        }
    };

    const openEditRef = () => {
        if (!s710) return;
        setRefForm({
            ird_submission_no: s710.schedule_10.ird_submission_no ?? '',
            payment_voucher_no: s710.schedule_10.payment_voucher_no ?? '',
        });
        setEditingRef(true);
    };

    const saveRef = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/vat-reports/reference', {
                method: 'PATCH',
                body: JSON.stringify({
                    vat_period: periodCode,
                    ird_submission_no: refForm.ird_submission_no.trim() || null,
                    payment_voucher_no: refForm.payment_voucher_no.trim() || null,
                }),
            });
            setEditingRef(false);
            setMessage(`Updated IRD reference for ${periodCode}.`);
            loadReports();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update IRD reference');
        }
    };

    const exportSalesCsv = () => {
        if (!s9) return;
        downloadCsv(
            `vat-schedule-9-sales-${companyFileTag(company)}-${periodCode}.csv`,
            ['S.No', 'Doc Type', 'BS Date', 'AD Date', 'Invoice #', 'Buyer Name', 'Buyer PAN', 'Total Sales', 'Exempt', 'Zero-Rated Export', 'Taxable Sales', 'Output VAT 13%'],
            s9.rows.map((r) => [r.sno, r.doc_type, r.bs_date, r.ad_date, r.invoice_number, r.buyer_name, r.buyer_pan, r.total_sales_npr, r.exempt_sales_npr, r.zero_rated_export_npr, r.taxable_sales_npr, r.output_vat_npr])
        );
    };

    const exportPurchasesCsv = () => {
        if (!s8) return;
        downloadCsv(
            `vat-schedule-8-purchases-${companyFileTag(company)}-${periodCode}.csv`,
            ['S.No', 'Doc Type', 'BS Date', 'AD Date', 'Bill / Customs #', 'Supplier Name', 'Supplier PAN', 'Total Purchase', 'Exempt', 'Taxable Purchase', 'Claimable VAT', 'Non-Claimable VAT'],
            s8.rows.map((r) => [r.sno, r.doc_type, r.bs_date, r.ad_date, r.vendor_invoice_or_customs_no, r.supplier_name, r.supplier_pan, r.total_purchase_npr, r.exempt_purchase_npr, r.taxable_purchase_npr, r.claimable_input_vat_npr, r.non_claimable_input_vat_npr])
        );
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Nepal VAT Registers & Return (Schedules 7, 8, 9 & 10)"
                subtitle="Prepared under VAT Act, 2052 & VAT Rules, 2053 in Nepalese Rupees (NPR)."
                actions={
                    <select value={periodCode} onChange={(e) => setPeriodCode(e.target.value)} className="select select--sm">
                        {periods.map((p) => (
                            <option key={p.code} value={p.code}>
                                {p.label}
                            </option>
                        ))}
                    </select>
                }
            />

            {s710?.schedule_10?.disclaimer && <div className="alert alert--warn text-[12.5px]">{s710.schedule_10.disclaimer}</div>}

            {message && <div className="alert alert--good">{message}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="VAT Schedules"
                items={[
                    { key: 's7_10', label: 'Schedule 7 & 10 (VAT Ledger & Return)' },
                    { key: 's9', label: 'Schedule 9 (Sales Register)', count: s9?.rows.length },
                    { key: 's8', label: 'Schedule 8 (Purchase Register)', count: s8?.rows.length },
                ]}
            />

            {tab === 's7_10' && s710 && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <section className="card space-y-3">
                        <div className="chead mb-0">
                            <h2>Schedule 7 — VAT Account Ledger ({periodCode})</h2>
                            <p>Output VAT offset against claimable input VAT and opening credits.</p>
                        </div>
                        <div className="divide-y text-[13.5px]" style={{ borderColor: 'var(--line)' }}>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Sales Output VAT (13%)</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_7.sales_output_vat_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Reverse Charge Output VAT (13%)</span>
                                <span className="font-mono font-semibold">
                                    {formatMoney(s710.schedule_7.reverse_charge_output_vat_npr)}
                                </span>
                            </div>
                            <div className="py-2.5 flex justify-between font-semibold">
                                <span>Total Output VAT</span>
                                <span className="font-mono">{formatMoney(s710.schedule_7.total_output_vat_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between" style={{ color: 'var(--good)' }}>
                                <span>Less: Claimable Input VAT</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_7.claimable_input_vat_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between text-[12px]" style={{ color: 'var(--muted)' }}>
                                <span>Non-Claimable Input VAT (Capitalized/Expensed)</span>
                                <span className="font-mono">{formatMoney(s710.schedule_7.non_claimable_input_vat_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Less: Opening Credit Carried Forward</span>
                                <span className="font-mono font-semibold">
                                    {formatMoney(s710.schedule_7.opening_credit_carried_forward_npr)}
                                </span>
                            </div>
                            <div className="py-3 flex justify-between font-bold" style={{ color: 'var(--accent-text)' }}>
                                <span>Net VAT Payable</span>
                                <span className="font-mono">{formatMoney(s710.schedule_7.net_vat_payable_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between font-semibold">
                                <span>Excess Credit Carried Forward</span>
                                <span className="font-mono">{formatMoney(s710.schedule_7.closing_credit_carried_forward_npr)}</span>
                            </div>
                        </div>
                    </section>

                    <section className="card space-y-4">
                        <div className="flex items-start justify-between gap-2">
                            <div className="chead mb-0">
                                <h2>Schedule 10 — VAT Return Summary</h2>
                                <p>
                                    Taxpayer: <strong>{s710.taxpayer.legal_name}</strong> · PAN/VAT:{' '}
                                    <strong className="font-mono">{s710.taxpayer.vat_number}</strong>
                                </p>
                            </div>
                            <span
                                className={`pill uppercase ${
                                    s710.schedule_10.status === 'finalized' ? 'pill--good' : 'pill--warn'
                                }`}
                            >
                                {s710.schedule_10.status}
                            </span>
                        </div>
                        <div className="text-[12.5px]" style={{ color: 'var(--muted)' }}>
                            IRD Office: {s710.taxpayer.ird_office_name} · Statutory Due Date:{' '}
                            <strong style={{ color: 'var(--ink)' }}>{s710.schedule_10.due_date}</strong>
                        </div>
                        <div className="divide-y text-[13.5px]" style={{ borderColor: 'var(--line)' }}>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Taxable Sales (Excl. VAT)</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_10.taxable_sales_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Zero-Rated Export Sales (0%)</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_10.export_sales_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Exempt Sales</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_10.exempt_sales_npr)}</span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Taxable Purchases & Imports (Excl. VAT)</span>
                                <span className="font-mono font-semibold">
                                    {formatMoney(s710.schedule_10.taxable_purchases_npr)}
                                </span>
                            </div>
                            <div className="py-2.5 flex justify-between">
                                <span style={{ color: 'var(--muted)' }}>Exempt Purchases</span>
                                <span className="font-mono font-semibold">{formatMoney(s710.schedule_10.exempt_purchases_npr)}</span>
                            </div>
                        </div>
                        {canFinalize && s710.schedule_10.status !== 'finalized' && (
                            <div className="space-y-2.5 pt-2 border-t border-[var(--line)]">
                                <div>
                                    <label className="field-label--sub">IRD VAT Submission No. (Optional)</label>
                                    <input
                                        placeholder="e.g. IRD-SUB-2083-08"
                                        value={irdSubNo}
                                        onChange={(e) => setIrdSubNo(e.target.value)}
                                        className="input input--sm font-mono w-full"
                                    />
                                </div>
                                <button type="button" onClick={finalizeReturn} className="btn btn--primary w-full">
                                    Finalize & Lock VAT Period {periodCode}
                                </button>
                            </div>
                        )}
                        {s710.schedule_10.vat_return_id && (
                            <div className="pt-3 border-t border-[var(--line)] space-y-3 text-[13px]">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <strong>Ledger Settlement:</strong>{' '}
                                        <span className={`pill ${s710.schedule_10.settlement_status === 'settled' ? 'pill--good' : 'pill--warn'}`}>
                                            {s710.schedule_10.settlement_status}
                                        </span>
                                        {s710.schedule_10.settlement_journal_entry_number && (
                                            <span className="ml-2 font-mono muted">JE {s710.schedule_10.settlement_journal_entry_number}</span>
                                        )}
                                    </div>
                                    <AttachmentCell
                                        entityType="vat_return"
                                        entityId={s710.schedule_10.vat_return_id}
                                        attachments={s710.schedule_10.attachments}
                                        canUpload={canFinalize}
                                        onUploaded={loadReports}
                                    />
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2 text-[12px]">
                                    <div className="muted font-mono">
                                        {s710.schedule_10.ird_submission_no ? (
                                            <>
                                                IRD Submission: {s710.schedule_10.ird_submission_no}
                                                {s710.schedule_10.payment_voucher_no ? ` · Voucher: ${s710.schedule_10.payment_voucher_no}` : ''}
                                            </>
                                        ) : (
                                            'IRD Submission No. not added yet'
                                        )}
                                    </div>
                                    {canFinalize && !editingRef && (
                                        <button type="button" onClick={openEditRef} className="btn btn--sm">
                                            {s710.schedule_10.ird_submission_no ? 'Edit IRD Ref' : '+ Add IRD Submission No.'}
                                        </button>
                                    )}
                                </div>
                                {canFinalize && editingRef && (
                                    <form onSubmit={saveRef} className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-2 border-t border-[var(--line)] items-end">
                                        <div>
                                            <label className="field-label--sub">IRD Submission No.</label>
                                            <input
                                                placeholder="e.g. IRD-SUB-2083-05"
                                                value={refForm.ird_submission_no}
                                                onChange={(e) => setRefForm({ ...refForm, ird_submission_no: e.target.value })}
                                                className="input input--sm font-mono w-full"
                                            />
                                        </div>
                                        <div>
                                            <label className="field-label--sub">IRD Payment Voucher No.</label>
                                            <input
                                                placeholder="e.g. VCH-2083-001"
                                                value={refForm.payment_voucher_no}
                                                onChange={(e) => setRefForm({ ...refForm, payment_voucher_no: e.target.value })}
                                                className="input input--sm font-mono w-full"
                                            />
                                        </div>
                                        <div className="flex gap-1.5">
                                            <button type="submit" className="btn btn--sm btn--primary flex-1">
                                                Save Ref
                                            </button>
                                            <button type="button" onClick={() => setEditingRef(false)} className="btn btn--sm">
                                                Cancel
                                            </button>
                                        </div>
                                    </form>
                                )}
                                {canFinalize && s710.schedule_10.settlement_status !== 'settled' && (
                                    <form onSubmit={settleVat} className="space-y-2.5 pt-2 border-t border-[var(--line)]">
                                        <div className="text-[12.5px] font-semibold">Record IRD VAT Payment & Offset GL (2200 vs 1200)</div>
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                            <div>
                                                <label className="field-label--sub">Payment Date (BS / AD)</label>
                                                <DualDateInput
                                                    value={settleForm.payment_date}
                                                    onChange={(v) => setSettleForm({ ...settleForm, payment_date: v })}
                                                    size="sm"
                                                />
                                            </div>
                                            <div>
                                                <label className="field-label--sub">Bank / Cash Account</label>
                                                <select
                                                    value={settleForm.bank_account_id}
                                                    onChange={(e) => setSettleForm({ ...settleForm, bank_account_id: e.target.value })}
                                                    className="select select--sm w-full"
                                                >
                                                    <option value="">Select Bank / Cash</option>
                                                    {banks.map((b) => (
                                                        <option key={b.id} value={b.id}>
                                                            {b.account_name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="field-label--sub">IRD Submission No.</label>
                                                <input
                                                    placeholder="e.g. IRD-SUB-2083-05"
                                                    value={settleForm.ird_submission_no}
                                                    onChange={(e) => setSettleForm({ ...settleForm, ird_submission_no: e.target.value })}
                                                    className="input input--sm font-mono w-full"
                                                />
                                            </div>
                                            <div>
                                                <label className="field-label--sub">IRD Payment Voucher No.</label>
                                                <input
                                                    placeholder="e.g. VCH-2083-001"
                                                    value={settleForm.payment_voucher_no}
                                                    onChange={(e) => setSettleForm({ ...settleForm, payment_voucher_no: e.target.value })}
                                                    className="input input--sm font-mono w-full"
                                                />
                                            </div>
                                        </div>
                                        <button type="submit" className="btn btn--sm btn--primary w-full">
                                            Post VAT Settlement ({formatMoney(s710.schedule_7.net_vat_payable_npr)})
                                        </button>
                                    </form>
                                )}
                            </div>
                        )}
                    </section>
                </div>
            )}

            {tab === 's9' && s9 && (
                <section className="card card--flush">
                    <div className="p-3 border-b border-[var(--line)] flex justify-between items-center">
                        <span className="text-[13px] font-semibold">Schedule 9 — Sales Register ({periodCode})</span>
                        <button type="button" onClick={exportSalesCsv} className="btn btn--sm">
                            <Download className="w-3.5 h-3.5" /> Export Sales CSV
                        </button>
                    </div>
                    <div className="table-wrap">
                        <table className="table table--sticky">
                            <thead>
                                <tr>
                                    <th>S.No</th>
                                    <th>BS Date</th>
                                    <th>Invoice / Note #</th>
                                    <th>Buyer Name</th>
                                    <th>Buyer PAN</th>
                                    <th className="r">Total Sales</th>
                                    <th className="r">Exempt</th>
                                    <th className="r">Zero-Rated Export</th>
                                    <th className="r">Taxable Sales</th>
                                    <th className="r">Output VAT (13%)</th>
                                </tr>
                            </thead>
                            <tbody>
                                {s9.rows.map((r) => (
                                    <tr key={r.sno}>
                                        <td className="muted">{r.sno}</td>
                                        <td className="muted font-mono">{r.bs_date}</td>
                                        <td className="font-mono">{r.invoice_number}</td>
                                        <td>{r.buyer_name}</td>
                                        <td className="muted font-mono">{r.buyer_pan ?? '—'}</td>
                                        <td className="r font-mono">{r.total_sales_npr}</td>
                                        <td className="r muted font-mono">{r.exempt_sales_npr}</td>
                                        <td className="r muted font-mono">{r.zero_rated_export_npr}</td>
                                        <td className="r font-mono">{r.taxable_sales_npr}</td>
                                        <td className="r bold font-mono">{r.output_vat_npr}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colSpan={5}>Period Totals (NPR)</td>
                                    <td className="r font-mono">{s9.totals.total_sales_npr}</td>
                                    <td className="r font-mono">{s9.totals.exempt_sales_npr}</td>
                                    <td className="r font-mono">{s9.totals.zero_rated_export_npr}</td>
                                    <td className="r font-mono">{s9.totals.taxable_sales_npr}</td>
                                    <td className="r font-mono">{s9.totals.output_vat_npr}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            )}

            {tab === 's8' && s8 && (
                <section className="card card--flush">
                    <div className="p-3 border-b border-[var(--line)] flex justify-between items-center">
                        <span className="text-[13px] font-semibold">Schedule 8 — Purchase Register ({periodCode})</span>
                        <button type="button" onClick={exportPurchasesCsv} className="btn btn--sm">
                            <Download className="w-3.5 h-3.5" /> Export Purchases CSV
                        </button>
                    </div>
                    <div className="table-wrap">
                        <table className="table table--sticky">
                            <thead>
                                <tr>
                                    <th>S.No</th>
                                    <th>BS Date</th>
                                    <th>Bill / Customs #</th>
                                    <th>Supplier Name</th>
                                    <th>Supplier PAN</th>
                                    <th className="r">Total Purchase</th>
                                    <th className="r">Exempt</th>
                                    <th className="r">Taxable</th>
                                    <th className="r">Claimable VAT</th>
                                    <th className="r">Non-Claimable VAT</th>
                                </tr>
                            </thead>
                            <tbody>
                                {s8.rows.map((r) => (
                                    <tr key={r.sno}>
                                        <td className="muted">{r.sno}</td>
                                        <td className="muted font-mono">{r.bs_date}</td>
                                        <td className="font-mono">{r.vendor_invoice_or_customs_no}</td>
                                        <td>{r.supplier_name}</td>
                                        <td className="muted font-mono">{r.supplier_pan ?? '—'}</td>
                                        <td className="r font-mono">{r.total_purchase_npr}</td>
                                        <td className="r muted font-mono">{r.exempt_purchase_npr}</td>
                                        <td className="r font-mono">{r.taxable_purchase_npr}</td>
                                        <td className="r bold font-mono" style={{ color: 'var(--good)' }}>
                                            {r.claimable_input_vat_npr}
                                        </td>
                                        <td className="r font-mono" style={{ color: 'var(--warn)' }}>
                                            {r.non_claimable_input_vat_npr}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colSpan={5}>Period Totals (NPR)</td>
                                    <td className="r font-mono">{s8.totals.total_purchase_npr}</td>
                                    <td className="r font-mono">{s8.totals.exempt_purchase_npr}</td>
                                    <td className="r font-mono">{s8.totals.taxable_purchase_npr}</td>
                                    <td className="r font-mono" style={{ color: 'var(--good)' }}>
                                        {s8.totals.claimable_input_vat_npr}
                                    </td>
                                    <td className="r font-mono" style={{ color: 'var(--warn)' }}>
                                        {s8.totals.non_claimable_input_vat_npr}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            )}
        </div>
    );
}
