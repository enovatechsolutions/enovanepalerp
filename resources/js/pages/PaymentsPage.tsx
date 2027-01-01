import React, { useEffect, useRef, useState } from 'react';
import { Ban, CheckCircle2, Printer, X } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DepositTdsDialog } from '../components/DepositTdsDialog';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { rateToSend, storedRate, useExchangeRate } from '../lib/exchangeRate';
import { cashPaymentLimit } from '../lib/incomeTax';
import { movePill } from '../lib/motion';
import { AttachmentRecord, BankAccount, Client, CurrencyList, ExchangeRate, Vendor } from '../types';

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

interface AllocationSummary {
    id: number;
    allocatable_type: string;
    allocatable_id: number;
    cash_allocated_amount: string;
    tds_allocated_amount: string;
    allocatable?: {
        invoice_number?: string;
        bill_number?: string;
    } | null;
}

interface PaymentRow {
    id: number;
    payment_number: string;
    direction: string;
    bank_account_id: number;
    payment_date: string;
    bs_date: string;
    payment_method: string;
    reference_no: string | null;
    cheque_number: string | null;
    cheque_bank_name: string | null;
    cheque_date: string | null;
    cheque_bs_date: string | null;
    cheque_received_date: string | null;
    cheque_received_bs_date: string | null;
    cheque_cleared_date: string | null;
    cheque_cleared_bs_date: string | null;
    cheque_status: 'pending' | 'cleared' | 'bounced' | null;
    cheque_bounce_reason: string | null;
    currency_code: string;
    exchange_rate: string;
    net_cash_amount: string;
    tds_amount: string;
    fx_gain_loss_npr: string;
    status: string;
    client?: { name: string } | null;
    vendor?: { name: string } | null;
    bank_account?: { account_name: string } | null;
    allocations?: AllocationSummary[];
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

/** A payment cannot be taken back before its own date. Both dates are YYYY-MM-DD. */
function laterDate(a: string, b: string): string {
    return a > b ? a : b;
}

export function PaymentsPage() {
    const { company, hasPermission } = useAuth();
    const canPost = hasPermission('payments.post');
    const canReverse = hasPermission('payments.reverse');
    const canBounce = canReverse || canPost;
    const canManageTds = hasPermission('tds.manage');

    const todayIso = new Date().toISOString().slice(0, 10);

    const [tab, setTab] = useState<'payments' | 'cheques' | 'tds'>('payments');
    const [mode, setMode] = useState<'receipt' | 'disbursement'>('receipt');
    const [clients, setClients] = useState<Client[]>([]);
    const [vendors, setVendors] = useState<Vendor[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [exchangeRates, setExchangeRates] = useState<ExchangeRate[]>([]);
    const [invoices, setInvoices] = useState<OpenInvoice[]>([]);
    const [bills, setBills] = useState<OpenBill[]>([]);
    const [payments, setPayments] = useState<PaymentRow[]>([]);
    const [tdsEntries, setTdsEntries] = useState<TdsRow[]>([]);
    const [warning, setWarning] = useState<string | null>(null);
    const [certTds, setCertTds] = useState<TdsRow | null>(null);
    const [depositingTds, setDepositingTds] = useState<TdsRow | null>(null);
    const [error, setError] = useState<string | null>(null);

    const [partyId, setPartyId] = useState('');
    const [bankId, setBankId] = useState('');
    const [docId, setDocId] = useState('');
    const [paymentMethod, setPaymentMethod] = useState<'bank_transfer' | 'cheque' | 'connectips' | 'cash' | 'wire'>('bank_transfer');
    const [referenceNo, setReferenceNo] = useState('');
    const [payDate, setPayDate] = useState(todayIso);
    const [cashAmount, setCashAmount] = useState('0');
    const [tdsAmount, setTdsAmount] = useState('0');

    // Cheque tracking fields
    const [chequeNumber, setChequeNumber] = useState('');
    const [chequeBankName, setChequeBankName] = useState('');
    const [chequeReceivedDate, setChequeReceivedDate] = useState(todayIso);
    const [chequeDate, setChequeDate] = useState(todayIso);
    const [chequeStatusInput, setChequeStatusInput] = useState<'pending' | 'cleared'>('pending');
    const [chequeClearedDate, setChequeClearedDate] = useState(todayIso);

    // Clear-cheque modal state
    const [clearingCheque, setClearingCheque] = useState<PaymentRow | null>(null);
    const [reversingPayment, setReversingPayment] = useState<PaymentRow | null>(null);
    const [reversalDate, setReversalDate] = useState(todayIso);
    const [reversalReason, setReversalReason] = useState('');
    const [reverseBusy, setReverseBusy] = useState(false);

    const [clearModalDate, setClearModalDate] = useState(todayIso);
    const [clearModalBankId, setClearModalBankId] = useState('');
    const [clearModalFxRate, setClearModalFxRate] = useState<string | null>(null);
    const [clearModalNotes, setClearModalNotes] = useState('');
    const [clearBusy, setClearBusy] = useState(false);

    const load = () => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data));
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => setBanks(r.data));
        apiRequest<CurrencyList>('/currencies').then((r) => setExchangeRates(r.exchange_rates)).catch(() => {});
        apiRequest<{ data: OpenInvoice[] }>('/sales-invoices?status=posted').then((r) =>
            setInvoices(r.data.filter((i) => i.payment_status !== 'paid'))
        );
        apiRequest<{ data: OpenBill[] }>('/purchase-invoices?status=posted').then((r) =>
            setBills(r.data.filter((b) => b.payment_status !== 'paid'))
        );
        apiRequest<{ data: PaymentRow[] }>('/payments').then((r) => setPayments(r.data));
        apiRequest<{ data: TdsRow[] }>('/tds-entries').then((r) => setTdsEntries(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const effectivePaymentDate =
        paymentMethod === 'cheque' ? (chequeStatusInput === 'cleared' ? chequeClearedDate : chequeDate) : payDate;
    const cashLimit = cashPaymentLimit(effectivePaymentDate);
    // The amount is taken off the balance of the document, so it is in its currency, whatever the bank uses.
    const docCurrency =
        (mode === 'receipt' ? invoices : bills).find((d) => String(d.id) === docId)?.currency_code ?? 'NPR';
    const [fxRate, setFxRate] = useExchangeRate(exchangeRates, docCurrency, effectivePaymentDate);
    const clearingFxRate =
        clearModalFxRate ?? storedRate(exchangeRates, clearingCheque?.currency_code ?? 'NPR', clearModalDate);

    const chooseDoc = (id: string) => {
        setDocId(id);
        setFxRate(null);
    };

    const submitPayment = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setWarning(null);
        const isCheque = paymentMethod === 'cheque';

        const basePayload: Record<string, unknown> = {
            bank_account_id: Number(bankId),
            payment_date: effectivePaymentDate,
            payment_method: paymentMethod,
            reference_no: isCheque ? chequeNumber : referenceNo || null,
            currency_code: docCurrency,
            exchange_rate: rateToSend(fxRate),
            ...(isCheque
                ? {
                      cheque_number: chequeNumber,
                      cheque_bank_name: chequeBankName || null,
                      cheque_received_date: chequeReceivedDate,
                      cheque_date: chequeDate,
                      cheque_status: chequeStatusInput,
                      ...(chequeStatusInput === 'cleared' ? { cheque_cleared_date: chequeClearedDate } : {}),
                  }
                : {}),
        };

        try {
            if (mode === 'receipt') {
                await apiRequest('/payments/receipts', {
                    method: 'POST',
                    body: JSON.stringify({
                        ...basePayload,
                        client_id: Number(partyId),
                        allocations: [
                            {
                                sales_invoice_id: Number(docId),
                                cash_amount: Number(cashAmount),
                                tds_amount: Number(tdsAmount || 0),
                            },
                        ],
                    }),
                });
            } else {
                const res = await apiRequest<{ compliance_warning?: string | null }>('/payments/disbursements', {
                    method: 'POST',
                    body: JSON.stringify({
                        ...basePayload,
                        vendor_id: Number(partyId),
                        allocations: [
                            {
                                purchase_invoice_id: Number(docId),
                                cash_amount: Number(cashAmount),
                            },
                        ],
                    }),
                });
                if (res.compliance_warning) {
                    setWarning(res.compliance_warning);
                }
            }

            chooseDoc('');
            setCashAmount('0');
            setTdsAmount('0');
            setReferenceNo('');
            setChequeNumber('');
            setChequeBankName('');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Payment failed');
        }
    };

    const openClearModal = (row: PaymentRow) => {
        setClearingCheque(row);
        setClearModalDate(todayIso);
        setClearModalBankId(String(row.bank_account_id));
        setClearModalFxRate(null);
        setClearModalNotes('');
    };

    const submitClearCheque = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!clearingCheque) return;
        setClearBusy(true);
        setError(null);
        try {
            await apiRequest(`/payments/${clearingCheque.id}/clear-cheque`, {
                method: 'POST',
                body: JSON.stringify({
                    cleared_date: clearModalDate,
                    bank_account_id: clearModalBankId ? Number(clearModalBankId) : null,
                    exchange_rate: rateToSend(clearingFxRate),
                    notes: clearModalNotes || null,
                }),
            });
            setClearingCheque(null);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to clear cheque');
        } finally {
            setClearBusy(false);
        }
    };

    const openReverseModal = (row: PaymentRow) => {
        setError(null);
        setReversingPayment(row);
        setReversalDate(laterDate(todayIso, row.payment_date));
        setReversalReason('');
    };

    const closeReverseModal = () => {
        if (reverseBusy) return;
        setReversingPayment(null);
        setError(null);
    };

    const submitReversal = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!reversingPayment) return;
        setReverseBusy(true);
        setError(null);
        try {
            await apiRequest(`/payments/${reversingPayment.id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: reversalDate, reason: reversalReason }),
            });
            setReversingPayment(null);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reverse payment');
        } finally {
            setReverseBusy(false);
        }
    };

    const handleBounceCheque = async (row: PaymentRow) => {
        const reason = window.prompt(
            `Reason for bouncing/dishonouring Cheque #${row.cheque_number || row.payment_number}:`,
            'Insufficient funds / Returned by bank'
        );
        if (!reason) return;
        setError(null);
        try {
            await apiRequest(`/payments/${row.id}/bounce-cheque`, {
                method: 'POST',
                body: JSON.stringify({
                    reason,
                    bounce_date: laterDate(todayIso, row.payment_date),
                }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to mark cheque bounced');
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

    const undoVerification = async (row: TdsRow) => {
        if (!window.confirm(`Set the TDS of ${row.party?.name ?? 'this client'} back to pending and remove its certificate number?`)) return;
        setError(null);
        try {
            await apiRequest(`/tds-entries/${row.id}/unverify`, { method: 'POST' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to undo the verification');
        }
    };

    const partyInvoices = invoices.filter((i) => String(i.client_id) === partyId);
    const partyBills = bills.filter((b) => String(b.vendor_id) === partyId);
    const chequePayments = payments.filter((p) => p.payment_method === 'cheque');
    const pendingChequesCount = chequePayments.filter((p) => p.cheque_status === 'pending').length;

    const segRef = useRef<HTMLDivElement>(null);
    const segThumbRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const activeBtn = segRef.current?.querySelector<HTMLElement>('button[aria-pressed="true"]') ?? null;
        movePill(segThumbRef.current, activeBtn, { radius: 8, animate: true });
    }, [mode, tab]);

    const statusBadgeClass = (status: string) => {
        if (['posted', 'cleared', 'settled', 'verified'].includes(status)) return 'pill--good';
        if (status === 'pending_clearance' || status === 'pending') return 'pill--warn';
        return 'pill--bad';
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Payments, Receipts, Cheques & TDS Tracking"
                subtitle="Partial invoice/bill allocations, post-dated & cleared cheque tracking, FX gain/loss, and IRD TDS ledger."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Payments, cheques and TDS"
                items={[
                    { key: 'payments', label: 'Payments & Receipts', count: payments.length },
                    {
                        key: 'cheques',
                        label: 'Cheque Register',
                        count: pendingChequesCount > 0 ? pendingChequesCount : chequePayments.length,
                    },
                    { key: 'tds', label: 'TDS Receivable / Payable', count: tdsEntries.length },
                ]}
            />

            {warning && <div className="alert alert--warn">{warning}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            {tab !== 'tds' ? (
                <>
                    {canPost && (
                        <form onSubmit={submitPayment} className="card space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="chead mb-0">
                                    <h2>Record Payment / Receipt</h2>
                                    <p>Settle customer invoices or vendor bills via Bank, ConnectIPS, Cash, or Cheque.</p>
                                </div>
                                <div ref={segRef} className="seg" role="group" aria-label="Payment direction">
                                    <div ref={segThumbRef} className="seg__thumb" />
                                    <button
                                        type="button"
                                        aria-pressed={mode === 'receipt'}
                                        onClick={() => {
                                            setMode('receipt');
                                            setPartyId('');
                                            chooseDoc('');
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
                                            chooseDoc('');
                                        }}
                                    >
                                        Vendor Payment
                                    </button>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                                <div className="md:col-span-3">
                                    <label className="field-label">
                                        {mode === 'receipt' ? 'Client / Customer *' : 'Vendor / Supplier *'}
                                    </label>
                                    <select
                                        required
                                        value={partyId}
                                        onChange={(e) => {
                                            setPartyId(e.target.value);
                                            chooseDoc('');
                                        }}
                                        className="select w-full"
                                    >
                                        <option value="">{mode === 'receipt' ? 'Select Client' : 'Select Vendor'}</option>
                                        {(mode === 'receipt' ? clients : vendors).map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="md:col-span-3">
                                    <label className="field-label">
                                        {mode === 'receipt' ? 'Open Invoice *' : 'Open Purchase Bill *'}
                                    </label>
                                    <select
                                        required
                                        value={docId}
                                        onChange={(e) => chooseDoc(e.target.value)}
                                        className="select w-full"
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
                                </div>
                                <div className="md:col-span-3">
                                    <label className="field-label">Bank / Cash Account *</label>
                                    <select
                                        required
                                        value={bankId}
                                        onChange={(e) => setBankId(e.target.value)}
                                        className="select w-full"
                                    >
                                        <option value="">Select Bank / Cash</option>
                                        {banks.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                {b.account_name} ({b.currency_code})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="md:col-span-3">
                                    <label className="field-label">Payment Method *</label>
                                    <select
                                        value={paymentMethod}
                                        onChange={(e) => setPaymentMethod(e.target.value as typeof paymentMethod)}
                                        className="select w-full"
                                    >
                                        <option value="bank_transfer">Bank Transfer / IPS</option>
                                        <option value="cheque">Cheque (PDC / Cleared)</option>
                                        <option value="connectips">ConnectIPS / FonePay</option>
                                        <option value="cash">Cash</option>
                                        <option value="wire">International Wire / SWIFT</option>
                                    </select>
                                </div>

                                {paymentMethod !== 'cheque' && (
                                    <>
                                        <div className="md:col-span-4">
                                            <label className="field-label">Payment Date (BS / AD) *</label>
                                            <DualDateInput
                                                required
                                                value={payDate}
                                                onChange={setPayDate}
                                                ariaLabel="Payment date"
                                            />
                                        </div>
                                        <div className="md:col-span-2">
                                            <label className="field-label">Reference / Txn #</label>
                                            <input
                                                placeholder="e.g. IPS-9921"
                                                value={referenceNo}
                                                onChange={(e) => setReferenceNo(e.target.value)}
                                                className="input w-full font-mono"
                                            />
                                        </div>
                                    </>
                                )}

                                <div className="md:col-span-3">
                                    <label className="field-label">
                                        Net Cash / Cheque Amount{docCurrency !== 'NPR' && ` (${docCurrency})`} *
                                    </label>
                                    <input
                                        required
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="e.g. 25000.00"
                                        value={cashAmount}
                                        onChange={(e) => setCashAmount(e.target.value)}
                                        className="input text-right font-mono w-full"
                                    />
                                </div>
                                {mode === 'receipt' && (
                                    <div className="md:col-span-3">
                                        <label className="field-label">
                                            Client TDS Withheld{docCurrency !== 'NPR' && ` (${docCurrency})`}
                                        </label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="0.00"
                                            value={tdsAmount}
                                            onChange={(e) => setTdsAmount(e.target.value)}
                                            className="input text-right font-mono w-full"
                                        />
                                    </div>
                                )}
                                {docCurrency !== 'NPR' && (
                                    <div className="md:col-span-3">
                                        <label className="field-label">FX Rate (to NPR)</label>
                                        <input
                                            type="number"
                                            step="any"
                                            min="0.0001"
                                            placeholder="Stored rate"
                                            value={fxRate}
                                            onChange={(e) => setFxRate(e.target.value)}
                                            className="input text-right font-mono w-full"
                                        />
                                    </div>
                                )}
                            </div>

                            {paymentMethod === 'cheque' && (
                                <div className="rounded-lg border border-[var(--line)] bg-[var(--bg-2)] p-4 space-y-3">
                                    <div className="text-xs bold uppercase tracking-wide">
                                        Cheque Details & Clearance Tracking
                                    </div>
                                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                                        <div className="md:col-span-3">
                                            <label className="field-label">Cheque Number *</label>
                                            <input
                                                required
                                                placeholder="e.g. CHQ-045891"
                                                value={chequeNumber}
                                                onChange={(e) => setChequeNumber(e.target.value)}
                                                className="input font-mono w-full"
                                            />
                                        </div>
                                        <div className="md:col-span-3">
                                            <label className="field-label">Cheque Bank Name</label>
                                            <input
                                                placeholder="e.g. Nabil / NIC Asia"
                                                value={chequeBankName}
                                                onChange={(e) => setChequeBankName(e.target.value)}
                                                className="input w-full"
                                            />
                                        </div>
                                        <div className="md:col-span-3">
                                            <label className="field-label">
                                                {mode === 'receipt' ? 'Cheque Receive Date (BS / AD) *' : 'Cheque Issue Date (BS / AD) *'}
                                            </label>
                                            <DualDateInput
                                                required
                                                value={chequeReceivedDate}
                                                onChange={setChequeReceivedDate}
                                                ariaLabel="Cheque receive date"
                                            />
                                        </div>
                                        <div className="md:col-span-3">
                                            <label className="field-label">Cheque Date (Printed on Cheque) *</label>
                                            <DualDateInput
                                                required
                                                value={chequeDate}
                                                onChange={setChequeDate}
                                                ariaLabel="Cheque date"
                                            />
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-center pt-1">
                                        <div className="md:col-span-6 flex flex-wrap gap-4 text-xs">
                                            <label className="flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="cheque_status_choice"
                                                    checked={chequeStatusInput === 'pending'}
                                                    onChange={() => setChequeStatusInput('pending')}
                                                />
                                                <span>
                                                    <strong>Pending Clearance (In Hand / PDC)</strong> — record cheque now, post bank & settle invoice when cleared
                                                </span>
                                            </label>
                                            <label className="flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="cheque_status_choice"
                                                    checked={chequeStatusInput === 'cleared'}
                                                    onChange={() => setChequeStatusInput('cleared')}
                                                />
                                                <span>
                                                    <strong>Already Cleared in Bank</strong> — enter amount received date
                                                </span>
                                            </label>
                                        </div>
                                        {chequeStatusInput === 'cleared' && (
                                            <div className="md:col-span-6">
                                                <label className="field-label">Amount Received / Cleared Date (BS / AD) *</label>
                                                <DualDateInput
                                                    required
                                                    value={chequeClearedDate}
                                                    onChange={setChequeClearedDate}
                                                    ariaLabel="Amount received date"
                                                />
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}

                            {mode === 'disbursement' &&
                                (paymentMethod === 'cash' || banks.find((b) => String(b.id) === bankId)?.is_cash) &&
                                Number(cashAmount) > cashLimit && (
                                    <div className="alert alert--warn text-[12.5px]">
                                        IRD Sec 21 Warning: Paying more than NPR {cashLimit.toLocaleString('en-US')} in Cash may disqualify this expense for corporate income tax deduction. Use Bank Transfer, Cheque, or ConnectIPS instead.
                                    </div>
                                )}

                            <button type="submit" className="btn btn--primary">
                                {paymentMethod === 'cheque' && chequeStatusInput === 'pending'
                                    ? `Save Pending Cheque (${mode === 'receipt' ? 'Client' : 'Vendor'})`
                                    : `Post ${mode === 'receipt' ? 'Receipt' : 'Vendor Payment'}`}
                            </button>
                        </form>
                    )}

                    {tab === 'cheques' ? (
                        <section className="card card--flush">
                            <div className="table-wrap">
                                <table className="table table--stack">
                                    <thead>
                                        <tr>
                                            <th>Cheque # & Bank</th>
                                            <th>Party & Invoice/Bill</th>
                                            <th>Cheque Receive Date</th>
                                            <th>Cheque Date</th>
                                            <th>Amount Received Date</th>
                                            <th className="r">Amount</th>
                                            <th>Status</th>
                                            <th className="r">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {chequePayments.length === 0 ? (
                                            <tr>
                                                <td colSpan={8} className="text-center py-8 muted">
                                                    No cheque payments recorded yet. Select Payment Method = Cheque above to record one.
                                                </td>
                                            </tr>
                                        ) : (
                                            chequePayments.map((p) => (
                                                <tr key={p.id}>
                                                    <td className="m-main">
                                                        <div className="font-mono bold">{p.cheque_number || p.reference_no}</div>
                                                        <div className="text-xs muted">
                                                            {p.cheque_bank_name || p.bank_account?.account_name || '—'} ·{' '}
                                                            <span className="font-mono">{p.payment_number}</span>
                                                        </div>
                                                    </td>
                                                    <td className="m-sub">
                                                        <div className="bold">{p.client?.name ?? p.vendor?.name}</div>
                                                        <div className="text-xs font-mono muted">
                                                            {p.allocations
                                                                ?.map((a) => a.allocatable?.invoice_number || a.allocatable?.bill_number)
                                                                .filter(Boolean)
                                                                .join(', ') || '—'}
                                                        </div>
                                                    </td>
                                                    <td className="font-mono text-xs whitespace-nowrap">
                                                        {p.cheque_received_date ? (
                                                            <>
                                                                <div>BS: {p.cheque_received_bs_date}</div>
                                                                <div className="muted">AD: {p.cheque_received_date}</div>
                                                            </>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </td>
                                                    <td className="font-mono text-xs whitespace-nowrap">
                                                        {p.cheque_date ? (
                                                            <>
                                                                <div>BS: {p.cheque_bs_date}</div>
                                                                <div className="muted">AD: {p.cheque_date}</div>
                                                            </>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </td>
                                                    <td className="font-mono text-xs whitespace-nowrap">
                                                        {p.cheque_cleared_date ? (
                                                            <>
                                                                <div className="bold text-emerald-700 dark:text-emerald-300">
                                                                    BS: {p.cheque_cleared_bs_date}
                                                                </div>
                                                                <div className="muted">AD: {p.cheque_cleared_date}</div>
                                                            </>
                                                        ) : (
                                                            <span className="muted italic">Awaiting clearance</span>
                                                        )}
                                                    </td>
                                                    <td className="r m-end font-mono bold">
                                                        {formatMoney(p.net_cash_amount, p.currency_code)}
                                                        {Number(p.tds_amount) > 0 && (
                                                            <div className="text-[11px] muted">
                                                                +TDS {formatMoney(p.tds_amount, p.currency_code)}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="m-tag">
                                                        <span className={`pill ${statusBadgeClass(p.cheque_status || p.status)}`}>
                                                            {p.cheque_status === 'pending'
                                                                ? 'Pending Clearance'
                                                                : p.cheque_status === 'cleared'
                                                                  ? 'Cleared'
                                                                  : 'Bounced'}
                                                        </span>
                                                        {p.cheque_bounce_reason && (
                                                            <div className="text-[11px] text-red-600 mt-0.5 max-w-[160px]">
                                                                {p.cheque_bounce_reason}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="r m-act">
                                                        <div className="flex justify-end gap-1.5">
                                                            {p.cheque_status === 'pending' && canPost && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => openClearModal(p)}
                                                                    className="btn btn--sm btn--primary"
                                                                >
                                                                    <CheckCircle2 className="w-3.5 h-3.5" /> Mark Cleared
                                                                </button>
                                                            )}
                                                            {p.cheque_status !== 'bounced' && canBounce && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleBounceCheque(p)}
                                                                    className="btn btn--sm btn--danger"
                                                                >
                                                                    <Ban className="w-3.5 h-3.5" />{' '}
                                                                    {p.cheque_status === 'cleared' ? 'Bounced / Reverse' : 'Bounced'}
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
                    ) : (
                        <section className="card card--flush">
                            <div className="table-wrap">
                                <table className="table table--stack">
                                    <thead>
                                        <tr>
                                            <th>Payment #</th>
                                            <th>Type & Method</th>
                                            <th className="hide-sm">Date (AD / BS)</th>
                                            <th>Party</th>
                                            <th className="hide-sm">Bank / Cash</th>
                                            <th className="r">Cash Amount</th>
                                            <th className="r hide-sm">TDS</th>
                                            <th className="r hide-sm">FX Gain/Loss (NPR)</th>
                                            <th className="hide-sm">Proof</th>
                                            <th className="r">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {payments.length === 0 ? (
                                            <tr>
                                                <td colSpan={10} className="text-center py-8 muted">
                                                    No payments recorded yet.
                                                </td>
                                            </tr>
                                        ) : (
                                            payments.map((p) => (
                                                <tr
                                                    key={p.id}
                                                    className={p.status === 'reversed' || p.status === 'bounced' ? 'opacity-65' : undefined}
                                                >
                                                    <td className="m-main">
                                                        <div
                                                            className={`font-mono ${
                                                                p.status === 'reversed' || p.status === 'bounced' ? 'line-through' : ''
                                                            }`}
                                                        >
                                                            {p.payment_number}
                                                        </div>
                                                        <div className="mt-1">
                                                            <span className={`pill ${statusBadgeClass(p.status)}`}>
                                                                {p.status.replace('_', ' ')}
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="m-tag">
                                                        <span className={`pill ${p.direction === 'receipt' ? 'pill--good' : 'pill--info'}`}>
                                                            {p.direction}
                                                        </span>
                                                        <div className="text-[11px] muted mt-1 font-mono">
                                                            {p.payment_method === 'cheque'
                                                                ? `Chq #${p.cheque_number || p.reference_no || '—'}`
                                                                : p.payment_method}
                                                        </div>
                                                    </td>
                                                    <td className="muted hide-sm whitespace-nowrap font-mono text-xs">
                                                        {p.payment_method === 'cheque' ? (
                                                            <>
                                                                <div>Recv: {p.cheque_received_bs_date || p.bs_date} BS</div>
                                                                <div>Chq: {p.cheque_bs_date || p.bs_date} BS</div>
                                                                <div>
                                                                    Clr:{' '}
                                                                    {p.cheque_cleared_bs_date
                                                                        ? `${p.cheque_cleared_bs_date} BS`
                                                                        : 'Pending'}
                                                                </div>
                                                            </>
                                                        ) : (
                                                            <>
                                                                <div>AD: {p.payment_date}</div>
                                                                <div>BS: {p.bs_date}</div>
                                                            </>
                                                        )}
                                                    </td>
                                                    <td className="m-sub">{p.client?.name ?? p.vendor?.name}</td>
                                                    <td className="muted hide-sm">{p.bank_account?.account_name}</td>
                                                    <td
                                                        className={`r m-end bold font-mono ${
                                                            p.status === 'reversed' || p.status === 'bounced' ? 'line-through' : ''
                                                        }`}
                                                    >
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
                                                    <td className="r m-act">
                                                        {p.status === 'posted' && p.payment_method !== 'cheque' && canReverse && (
                                                            <button
                                                                type="button"
                                                                onClick={() => openReverseModal(p)}
                                                                className="btn btn--sm btn--danger"
                                                            >
                                                                Reverse
                                                            </button>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    )}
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
                                                <span className={`pill ${statusBadgeClass(t.status)}`}>
                                                    {t.status}
                                                    {t.certificate_or_voucher_no ? ` (${t.certificate_or_voucher_no})` : ''}
                                                </span>
                                            </td>
                                            <td className="r m-act">
                                                <div className="flex justify-end gap-1.5">
                                                    {t.direction === 'payable' && (
                                                        <button type="button" onClick={() => setCertTds(t)} className="btn btn--sm">
                                                            <Printer className="w-3.5 h-3.5" /> TDS Cert
                                                        </button>
                                                    )}
                                                    {canManageTds && t.status === 'pending' && t.direction === 'payable' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setError(null);
                                                                setDepositingTds(t);
                                                            }}
                                                            className="btn btn--sm"
                                                        >
                                                            Deposit to IRD
                                                        </button>
                                                    )}
                                                    {canManageTds && t.status === 'pending' && t.direction === 'receivable' && (
                                                        <button type="button" onClick={() => verifyTds(t)} className="btn btn--sm">
                                                            Verify Cert
                                                        </button>
                                                    )}
                                                    {canManageTds && t.status === 'verified' && (
                                                        <button type="button" onClick={() => undoVerification(t)} className="btn btn--sm">
                                                            Undo Verification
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

            {reversingPayment && (
                <div className="fixed inset-0 bg-black/60 flex items-center justify-center p-4 z-50" onClick={closeReverseModal}>
                    <form onSubmit={submitReversal} className="card max-w-lg w-full space-y-4" onClick={(e) => e.stopPropagation()}>
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="eyebrow">Reverse Payment</div>
                                <h3 className="text-base bold">{reversingPayment.payment_number}</h3>
                                <div className="text-xs muted">
                                    {reversingPayment.client?.name ?? reversingPayment.vendor?.name} ·{' '}
                                    {formatMoney(reversingPayment.net_cash_amount, reversingPayment.currency_code)}
                                </div>
                            </div>
                            <button type="button" onClick={closeReverseModal} className="btn btn--sm">
                                <X className="w-4 h-4" />
                            </button>
                        </div>

                        <div className="space-y-3">
                            <div>
                                <label className="field-label">Reversal Date (BS / AD) *</label>
                                <DualDateInput required value={reversalDate} onChange={setReversalDate} ariaLabel="Reversal date" />
                            </div>
                            <div>
                                <label className="field-label">Reason *</label>
                                <input
                                    required
                                    maxLength={300}
                                    value={reversalReason}
                                    onChange={(e) => setReversalReason(e.target.value)}
                                    className="input w-full"
                                />
                            </div>
                            <p className="text-xs muted">The invoices or bills it settled become unpaid again.</p>
                            {error && <div className="alert alert--bad">{error}</div>}
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button type="button" onClick={closeReverseModal} className="btn btn--sm">
                                Cancel
                            </button>
                            <button type="submit" disabled={reverseBusy} className="btn btn--danger">
                                {reverseBusy ? 'Reversing...' : 'Reverse Payment'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {clearingCheque && (
                <div className="fixed inset-0 bg-black/60 flex items-center justify-center p-4 z-50" onClick={() => setClearingCheque(null)}>
                    <form
                        onSubmit={submitClearCheque}
                        className="card max-w-lg w-full space-y-4"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="eyebrow">Cheque Clearance</div>
                                <h3 className="text-base bold">
                                    Mark Cheque #{clearingCheque.cheque_number} Cleared
                                </h3>
                                <div className="text-xs muted">
                                    {clearingCheque.client?.name ?? clearingCheque.vendor?.name} ·{' '}
                                    {formatMoney(clearingCheque.net_cash_amount, clearingCheque.currency_code)}
                                </div>
                            </div>
                            <button type="button" onClick={() => setClearingCheque(null)} className="btn btn--sm">
                                <X className="w-4 h-4" />
                            </button>
                        </div>

                        <div className="space-y-3">
                            <div>
                                <label className="field-label">Amount Received / Cleared Date (BS / AD) *</label>
                                <DualDateInput
                                    required
                                    value={clearModalDate}
                                    onChange={setClearModalDate}
                                    ariaLabel="Cheque cleared date"
                                />
                            </div>
                            <div>
                                <label className="field-label">Bank Account Credited / Debited *</label>
                                <select
                                    required
                                    value={clearModalBankId}
                                    onChange={(e) => setClearModalBankId(e.target.value)}
                                    className="select w-full"
                                >
                                    {banks.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.account_name} ({b.currency_code})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {clearingCheque.currency_code !== 'NPR' && (
                                <div>
                                    <label className="field-label">FX Rate on Clearance Date</label>
                                    <input
                                        type="number"
                                        step="any"
                                        min="0.0001"
                                        placeholder="Stored rate"
                                        value={clearingFxRate}
                                        onChange={(e) => setClearModalFxRate(e.target.value)}
                                        className="input font-mono w-full"
                                    />
                                </div>
                            )}
                            <div>
                                <label className="field-label">Remarks / Bank Slip Ref (optional)</label>
                                <input
                                    value={clearModalNotes}
                                    onChange={(e) => setClearModalNotes(e.target.value)}
                                    placeholder="e.g. Credited in Nabil Bank statement"
                                    className="input w-full"
                                />
                            </div>
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button type="button" onClick={() => setClearingCheque(null)} className="btn btn--sm">
                                Cancel
                            </button>
                            <button type="submit" disabled={clearBusy} className="btn btn--primary">
                                <CheckCircle2 className="w-4 h-4" />
                                {clearBusy ? 'Posting...' : 'Confirm Cleared & Post GL'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {depositingTds && (
                <DepositTdsDialog
                    tds={depositingTds}
                    banks={banks}
                    depositDate={todayIso}
                    onClose={() => setDepositingTds(null)}
                    onDeposited={() => {
                        setDepositingTds(null);
                        load();
                    }}
                />
            )}

            {certTds && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <div className="card max-w-lg w-full space-y-4">
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="text-[11px] uppercase muted">Income Tax Act, 2058 (Nepal)</div>
                                <h3 className="text-[17px] font-bold">TDS Withholding Certificate</h3>
                                <p className="text-[12.5px] muted">
                                    {company?.legal_name ?? company?.company_name} (PAN: {company?.pan_number || '—'})
                                </p>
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
                            <div>
                                <strong>Withholdee / Party:</strong> {certTds.party?.name} (PAN:{' '}
                                <span className="font-mono">{certTds.party?.pan_number || '—'}</span>)
                            </div>
                            <div>
                                <strong>Direction:</strong> {certTds.direction.toUpperCase()} · <strong>BS Period:</strong>{' '}
                                <span className="font-mono">{certTds.bs_period}</span>
                            </div>
                            <div>
                                <strong>Transaction Date:</strong>{' '}
                                <span className="font-mono">
                                    {certTds.bs_date} BS ({certTds.transaction_date})
                                </span>
                            </div>
                            <div>
                                <strong>TDS Section / Category:</strong> {certTds.tds_category?.section_ref ?? 'Sec 88'} —{' '}
                                {certTds.tds_category?.name ?? 'Client Withheld'} ({Number(certTds.tds_rate_snapshot)}%)
                            </div>
                            <div>
                                <strong>Taxable Base Amount:</strong>{' '}
                                <span className="font-mono">{formatMoney(certTds.taxable_base_npr)}</span>
                            </div>
                            <div>
                                <strong>Tax Deducted (TDS):</strong>{' '}
                                <span className="font-mono bold text-[15px]">{formatMoney(certTds.tds_amount_npr)}</span>
                            </div>
                            <div>
                                <strong>Status / IRD Voucher:</strong>{' '}
                                <span className="font-mono">
                                    {certTds.status} {certTds.certificate_or_voucher_no ? `(${certTds.certificate_or_voucher_no})` : ''}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
