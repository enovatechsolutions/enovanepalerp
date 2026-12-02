import React, { useEffect, useRef, useState } from 'react';
import { Printer } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { movePill } from '../lib/motion';
import { AttachmentRecord, BankAccount, Client, Vendor } from '../types';

interface OpenInvoice {
    id: number;
    invoice_number: string;
    client_id: number;
    currency_code: string;
    exchange_rate: string;
    grand_total: string;
    paid_amount: string;
    credited_amount: string;
    tds_withheld_amount: string;
    status: string;
    payment_status: string;
}

interface OpenBill {
    id: number;
    bill_number: string;
    vendor_id: number;
    currency_code: string;
    exchange_rate: string;
    net_payable_amount: string;
    paid_amount: string;
    debited_amount: string;
    status: string;
    payment_status: string;
}

interface PaymentRow {
    id: number;
    payment_number: string;
    direction: string;
    payment_date: string;
    bs_date: string;
    currency_code: string;
    net_cash_amount: string;
    tds_amount: string;
    fx_gain_loss_npr: string;
    client?: { name: string } | null;
    vendor?: { name: string } | null;
    bank_account?: { account_name: string } | null;
    attachments?: AttachmentRecord[];
}

interface TdsRow {
    id: number;
    direction: 'payable' | 'receivable';
    transaction_date: string;
    bs_date: string;
    bs_period: string;
    tds_rate_snapshot: string;
    taxable_base_npr: string;
    tds_amount_npr: string;
    status: string;
    certificate_or_voucher_no: string | null;
    party?: { name: string; pan_number?: string | null } | null;
    tds_category?: { code: string; name: string; section_ref: string } | null;
}

export function PaymentsPage() {
    const { hasPermission } = useAuth();
    const canPost = hasPermission('payments.post');
    const canManageTds = hasPermission('tds.manage');

    const [tab, setTab] = useState<'payments' | 'tds'>('payments');
    const [mode, setMode] = useState<'receipt' | 'disbursement'>('receipt');
    const [clients, setClients] = useState<Client[]>([]);
    const [vendors, setVendors] = useState<Vendor[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [invoices, setInvoices] = useState<OpenInvoice[]>([]);
    const [bills, setBills] = useState<OpenBill[]>([]);
    const [payments, setPayments] = useState<PaymentRow[]>([]);
    const [tdsEntries, setTdsEntries] = useState<TdsRow[]>([]);
    const [warning, setWarning] = useState<string | null>(null);
    const [certTds, setCertTds] = useState<TdsRow | null>(null);
    const [error, setError] = useState<string | null>(null);

    const [partyId, setPartyId] = useState('');
    const [bankId, setBankId] = useState('');
    const [docId, setDocId] = useState('');
    const [payDate, setPayDate] = useState(new Date().toISOString().slice(0, 10));
    const [cashAmount, setCashAmount] = useState('0');
    const [tdsAmount, setTdsAmount] = useState('0');
    const [fxRate, setFxRate] = useState('1');

    const load = () => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data));
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => setBanks(r.data));
        apiRequest<{ data: OpenInvoice[] }>('/sales-invoices?status=posted').then((r) => setInvoices(r.data.filter((i) => i.payment_status !== 'paid')));
        apiRequest<{ data: OpenBill[] }>('/purchase-invoices?status=posted').then((r) => setBills(r.data.filter((b) => b.payment_status !== 'paid')));
        apiRequest<{ data: PaymentRow[] }>('/payments').then((r) => setPayments(r.data));
        apiRequest<{ data: TdsRow[] }>('/tds-entries').then((r) => setTdsEntries(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const submitPayment = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setWarning(null);
        const bank = banks.find((b) => String(b.id) === bankId);
        try {
            if (mode === 'receipt') {
                await apiRequest('/payments/receipts', {
                    method: 'POST',
                    body: JSON.stringify({
                        client_id: Number(partyId),
                        bank_account_id: Number(bankId),
                        payment_date: payDate,
                        currency_code: bank?.currency_code ?? 'NPR',
                        exchange_rate: Number(fxRate),
                        allocations: [{
                            sales_invoice_id: Number(docId),
                            cash_amount: Number(cashAmount),
                            tds_amount: Number(tdsAmount || 0),
                        }],
                    }),
                });
            } else {
                const res = await apiRequest<{ compliance_warning?: string | null }>('/payments/disbursements', {
                    method: 'POST',
                    body: JSON.stringify({
                        vendor_id: Number(partyId),
                        bank_account_id: Number(bankId),
                        payment_date: payDate,
                        currency_code: bank?.currency_code ?? 'NPR',
                        exchange_rate: Number(fxRate),
                        allocations: [{
                            purchase_invoice_id: Number(docId),
                            cash_amount: Number(cashAmount),
                        }],
                    }),
                });
                if (res.compliance_warning) {
                    setWarning(res.compliance_warning);
                }
            }
            setDocId('');
            setCashAmount('0');
            setTdsAmount('0');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Payment failed');
        }
    };

    const settleTds = async (row: TdsRow) => {
        const voucher = window.prompt('Enter IRD e-TDS Deposit Voucher Number:');
        if (!voucher) return;
        const defaultBank = banks.find((b) => b.currency_code === 'NPR');
        if (!defaultBank) return;
        setError(null);
        try {
            await apiRequest(`/tds-entries/${row.id}/settle`, {
                method: 'POST',
                body: JSON.stringify({
                    bank_account_id: defaultBank.id,
                    settlement_date: new Date().toISOString().slice(0, 10),
                    voucher_no: voucher,
                }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to settle TDS');
        }
    };

    const verifyTds = async (row: TdsRow) => {
        const cert = window.prompt('Enter Client TDS Certificate / e-TDS Reference:');
        if (!cert) return;
        setError(null);
        try {
            await apiRequest(`/tds-entries/${row.id}/verify`, {
                method: 'POST',
                body: JSON.stringify({ certificate_no: cert }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to verify TDS');
        }
    };

    const partyInvoices = invoices.filter((i) => String(i.client_id) === partyId);
    const partyBills = bills.filter((b) => String(b.vendor_id) === partyId);

    const segRef = useRef<HTMLDivElement>(null);
    const segThumbRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const activeBtn = segRef.current?.querySelector<HTMLElement>('button[aria-pressed="true"]') ?? null;
        movePill(segThumbRef.current, activeBtn, { radius: 8, animate: true });
    }, [mode, tab]);

    return (
        <div className="space-y-6">
            <PageHeader
                title="Payments, Receipts & TDS Tracking"
                subtitle="Partial invoice/bill allocations, realized FX gain/loss, and IRD TDS Payable/Receivable ledger."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Payments and TDS"
                items={[
                    { key: 'payments', label: 'Payments & Receipts', count: payments.length },
                    { key: 'tds', label: 'TDS Receivable / Payable', count: tdsEntries.length },
                ]}
            />

            {warning && <div className="alert alert--warn">{warning}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            {tab === 'payments' ? (
                <>
                    {canPost && (
                        <form onSubmit={submitPayment} className="card space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="chead mb-0">
                                    <h2>Record Payment / Receipt</h2>
                                    <p>Settle customer invoices or vendor bills with TDS and FX tracking.</p>
                                </div>
                                <div ref={segRef} className="seg" role="group" aria-label="Payment direction">
                                    <div ref={segThumbRef} className="seg__thumb" />
                                    <button
                                        type="button"
                                        aria-pressed={mode === 'receipt'}
                                        onClick={() => {
                                            setMode('receipt');
                                            setPartyId('');
                                            setDocId('');
                                        }}
                                    >
                                        Client Receipt
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={mode === 'disbursement'}
                                        onClick={() => {
                                            setMode('disbursement');
                                            setPartyId('');
                                            setDocId('');
                                        }}
                                    >
                                        Vendor Payment
                                    </button>
                                </div>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-6 gap-3 items-start">
                                <select
                                    required
                                    value={partyId}
                                    onChange={(e) => {
                                        setPartyId(e.target.value);
                                        setDocId('');
                                    }}
                                    className="select"
                                >
                                    <option value="">{mode === 'receipt' ? 'Select Client' : 'Select Vendor'}</option>
                                    {(mode === 'receipt' ? clients : vendors).map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    required
                                    value={docId}
                                    onChange={(e) => setDocId(e.target.value)}
                                    className="select"
                                >
                                    <option value="">{mode === 'receipt' ? 'Select Open Invoice' : 'Select Open Bill'}</option>
                                    {mode === 'receipt'
                                        ? partyInvoices.map((i) => (
                                              <option key={i.id} value={i.id}>
                                                  {i.invoice_number} ({i.currency_code}{' '}
                                                  {Number(i.grand_total) -
                                                      Number(i.paid_amount) -
                                                      Number(i.credited_amount) -
                                                      Number(i.tds_withheld_amount)}
                                                  )
                                              </option>
                                          ))
                                        : partyBills.map((b) => (
                                              <option key={b.id} value={b.id}>
                                                  {b.bill_number} ({b.currency_code}{' '}
                                                  {Number(b.net_payable_amount) - Number(b.paid_amount) - Number(b.debited_amount)})
                                              </option>
                                          ))}
                                </select>
                                <select
                                    required
                                    value={bankId}
                                    onChange={(e) => setBankId(e.target.value)}
                                    className="select"
                                >
                                    <option value="">Bank / Cash</option>
                                    {banks.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.account_name} ({b.currency_code})
                                        </option>
                                    ))}
                                </select>
                                <DualDateInput
                                    required
                                    value={payDate}
                                    onChange={setPayDate}
                                    ariaLabel="Payment date"
                                />
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="Cash Amount"
                                    value={cashAmount}
                                    onChange={(e) => setCashAmount(e.target.value)}
                                    className="input text-right font-mono"
                                />
                                {mode === 'receipt' ? (
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="Client TDS Withheld"
                                        value={tdsAmount}
                                        onChange={(e) => setTdsAmount(e.target.value)}
                                        className="input text-right font-mono"
                                    />
                                ) : (
                                    <input
                                        type="number"
                                        step="0.0001"
                                        placeholder="FX Rate"
                                        value={fxRate}
                                        onChange={(e) => setFxRate(e.target.value)}
                                        className="input text-right font-mono"
                                    />
                                )}
                            </div>
                            {mode === 'disbursement' &&
                                banks.find((b) => String(b.id) === bankId)?.is_cash &&
                                Number(cashAmount) > 25000 && (
                                    <div className="alert alert--warn text-[12.5px]">
                                        IRD Sec 21 Warning: Paying more than NPR 25,000 in Cash may disqualify this expense for corporate income tax deduction. Use Nabil Bank Transfer instead.
                                    </div>
                                )}
                            <button type="submit" className="btn btn--primary">
                                Post {mode === 'receipt' ? 'Receipt' : 'Vendor Payment'}
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Payment #</th>
                                        <th>Type</th>
                                        <th className="hide-sm">Date (AD / BS)</th>
                                        <th>Party</th>
                                        <th className="hide-sm">Bank / Cash</th>
                                        <th className="r">Cash Amount</th>
                                        <th className="r hide-sm">TDS</th>
                                        <th className="r hide-sm">FX Gain/Loss (NPR)</th>
                                        <th className="hide-sm">Proof</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.length === 0 ? (
                                        <tr>
                                            <td colSpan={9} className="text-center py-8 muted">
                                                No payments recorded yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        payments.map((p) => (
                                            <tr key={p.id}>
                                                <td className="m-main font-mono">{p.payment_number}</td>
                                                <td className="m-tag">
                                                    <span className={`pill ${p.direction === 'receipt' ? 'pill--good' : 'pill--info'}`}>
                                                        {p.direction}
                                                    </span>
                                                </td>
                                                <td className="muted hide-sm">
                                                    {p.payment_date} ({p.bs_date})
                                                </td>
                                                <td className="m-sub">{p.client?.name ?? p.vendor?.name}</td>
                                                <td className="muted hide-sm">{p.bank_account?.account_name}</td>
                                                <td className="r m-end bold font-mono">
                                                    {formatMoney(p.net_cash_amount, p.currency_code)}
                                                </td>
                                                <td className="r muted hide-sm font-mono">
                                                    {formatMoney(p.tds_amount, p.currency_code)}
                                                </td>
                                                <td className="r muted hide-sm font-mono">{formatMoney(p.fx_gain_loss_npr)}</td>
                                                <td className="hide-sm">
                                                    <AttachmentCell
                                                        entityType="payment"
                                                        entityId={p.id}
                                                        attachments={p.attachments}
                                                        canUpload={canPost}
                                                        onUploaded={load}
                                                    />
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            ) : (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Direction</th>
                                    <th className="hide-sm">BS Period</th>
                                    <th>Party</th>
                                    <th className="hide-sm">Category</th>
                                    <th className="r hide-sm">Base (NPR)</th>
                                    <th className="r">TDS (NPR)</th>
                                    <th>Status / Voucher</th>
                                    <th className="r">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tdsEntries.length === 0 ? (
                                    <tr>
                                        <td colSpan={8} className="text-center py-8 muted">
                                            No TDS entries yet.
                                        </td>
                                    </tr>
                                ) : (
                                    tdsEntries.map((t) => (
                                        <tr key={t.id}>
                                            <td className="m-main uppercase">{t.direction}</td>
                                            <td className="muted font-mono hide-sm">{t.bs_period}</td>
                                            <td className="m-sub">{t.party?.name}</td>
                                            <td className="muted hide-sm">
                                                {t.tds_category?.code ?? 'Client Withheld'} ({Number(t.tds_rate_snapshot)}%)
                                            </td>
                                            <td className="r muted hide-sm font-mono">{formatMoney(t.taxable_base_npr)}</td>
                                            <td className="r m-end bold font-mono">{formatMoney(t.tds_amount_npr)}</td>
                                            <td className="m-tag">
                                                <span className={`pill ${t.status === 'pending' ? 'pill--warn' : 'pill--good'}`}>
                                                    {t.status}
                                                    {t.certificate_or_voucher_no ? ` (${t.certificate_or_voucher_no})` : ''}
                                                </span>
                                            </td>
                                            <td className="r m-act">
                                                <div className="flex justify-end gap-1.5">
                                                    <button type="button" onClick={() => setCertTds(t)} className="btn btn--sm">
                                                        <Printer className="w-3.5 h-3.5" /> TDS Cert
                                                    </button>
                                                    {canManageTds && t.status === 'pending' && t.direction === 'payable' && (
                                                        <button type="button" onClick={() => settleTds(t)} className="btn btn--sm">
                                                            Deposit to IRD
                                                        </button>
                                                    )}
                                                    {canManageTds && t.status === 'pending' && t.direction === 'receivable' && (
                                                        <button type="button" onClick={() => verifyTds(t)} className="btn btn--sm">
                                                            Verify Cert
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {certTds && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <div className="card max-w-lg w-full space-y-4">
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="text-[11px] uppercase muted">Income Tax Act, 2058 (Nepal)</div>
                                <h3 className="text-[17px] font-bold">TDS Withholding Certificate</h3>
                            </div>
                            <div className="flex gap-2 no-print">
                                <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                                    <Printer className="w-3.5 h-3.5" /> Print
                                </button>
                                <button type="button" onClick={() => setCertTds(null)} className="btn btn--sm">
                                    Close
                                </button>
                            </div>
                        </div>
                        <div className="space-y-2 text-[13px]">
                            <div><strong>Withholdee / Party:</strong> {certTds.party?.name} (PAN: <span className="font-mono">{certTds.party?.pan_number || '—'}</span>)</div>
                            <div><strong>Direction:</strong> {certTds.direction.toUpperCase()} · <strong>BS Period:</strong> <span className="font-mono">{certTds.bs_period}</span></div>
                            <div><strong>Transaction Date:</strong> <span className="font-mono">{certTds.bs_date} BS ({certTds.transaction_date})</span></div>
                            <div><strong>TDS Section / Category:</strong> {certTds.tds_category?.section_ref ?? 'Sec 88'} — {certTds.tds_category?.name ?? 'Client Withheld'} ({Number(certTds.tds_rate_snapshot)}%)</div>
                            <div><strong>Taxable Base Amount:</strong> <span className="font-mono">{formatMoney(certTds.taxable_base_npr)}</span></div>
                            <div><strong>Tax Deducted (TDS):</strong> <span className="font-mono bold text-[15px]">{formatMoney(certTds.tds_amount_npr)}</span></div>
                            <div><strong>Status / IRD Voucher:</strong> <span className="font-mono">{certTds.status} {certTds.certificate_or_voucher_no ? `(${certTds.certificate_or_voucher_no})` : ''}</span></div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
