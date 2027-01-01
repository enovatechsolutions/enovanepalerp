import React, { useEffect, useState } from 'react';
import { Printer, Trash2 } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { QuickSharedBillForm } from '../components/QuickSharedBillForm';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { amountToNprWords } from '../lib/csv';
import { AttachmentRecord, Client, CompanySetting, Item, SharedBillRecord, TaxRate } from '../types';

interface SalesLineForm {
    item_id: string;
    description: string;
    quantity: string;
    unit_price: string;
    discount_amount: string;
    tax_rate_id: string;
}

interface QuotationRow {
    id: number;
    quotation_number: string;
    quotation_date: string;
    bs_date: string;
    supply_type: string;
    currency_code: string;
    grand_total: string;
    status: string;
    client?: { id: number; name: string };
}

interface InvoiceRow {
    id: number;
    invoice_number: string;
    invoice_date: string;
    bs_date: string;
    vat_period: string;
    supply_type: string;
    currency_code: string;
    exchange_rate: string;
    taxable_amount: string;
    zero_rated_amount: string;
    vat_amount: string;
    grand_total: string;
    base_grand_total: string;
    paid_amount: string;
    credited_amount: string;
    status: string;
    payment_status: string;
    client?: { id: number; name: string; email?: string | null; pan_number?: string | null; vat_number?: string | null; address?: string | null; city?: string | null };
    attachments?: AttachmentRecord[];
}

interface CreditNoteRow {
    id: number;
    credit_note_number: string;
    note_date: string;
    bs_date: string;
    reason: string;
    currency_code: string;
    vat_amount: string;
    grand_total: string;
    status: string;
    client?: { id: number; name: string };
    sales_invoice?: { id: number; invoice_number: string };
}

export function SalesPage() {
    const { hasPermission } = useAuth();
    const canCreate = hasPermission('sales.create');
    const canPost = hasPermission('sales.post');
    const canReverse = hasPermission('sales.reverse');
    const canShare = hasPermission('bills.share');
    const canViewShared = canShare || hasPermission('bills.view_archive');

    const [tab, setTab] = useState<'invoices' | 'quotations' | 'credit_notes' | 'shared_bills'>('invoices');
    const [clients, setClients] = useState<Client[]>([]);
    const [items, setItems] = useState<Item[]>([]);
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [invoices, setInvoices] = useState<InvoiceRow[]>([]);
    const [quotations, setQuotations] = useState<QuotationRow[]>([]);
    const [creditNotes, setCreditNotes] = useState<CreditNoteRow[]>([]);
    const [sharedBills, setSharedBills] = useState<SharedBillRecord[]>([]);
    const [error, setError] = useState<string | null>(null);

    const [docType, setDocType] = useState<'invoice' | 'quotation'>('invoice');
    const [clientId, setClientId] = useState('');
    const [docDate, setDocDate] = useState(new Date().toISOString().slice(0, 10));
    const [supplyType, setSupplyType] = useState<'domestic_taxable' | 'export_zero_rated' | 'exempt'>('domestic_taxable');
    const [currencyCode, setCurrencyCode] = useState('NPR');
    const [exchangeRate, setExchangeRate] = useState('1');
    const [lines, setLines] = useState<SalesLineForm[]>([
        { item_id: '', description: '', quantity: '1', unit_price: '0', discount_amount: '0', tax_rate_id: '' },
    ]);
    const [printInvoice, setPrintInvoice] = useState<{
        invoice: InvoiceRow & {
            subtotal?: string;
            discount_total?: string;
            exempt_amount?: string;
            due_date?: string;
            notes?: string | null;
            items?: { id: number; description: string; quantity: string; unit_price: string; discount_amount: string; taxable_amount: string; vat_amount: string; line_total: string }[];
        };
        company: CompanySetting | null;
    } | null>(null);

    const load = () => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data));
        apiRequest<{ data: Item[] }>('/items').then((r) => setItems(r.data));
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<{ data: InvoiceRow[] }>('/sales-invoices').then((r) => setInvoices(r.data));
        apiRequest<{ data: QuotationRow[] }>('/quotations').then((r) => setQuotations(r.data));
        apiRequest<{ data: CreditNoteRow[] }>('/credit-notes').then((r) => setCreditNotes(r.data));
        if (canViewShared) {
            apiRequest<{ data: SharedBillRecord[] }>('/shared-bills')
                .then((r) => setSharedBills(r.data))
                .catch(() => {});
        }
    };

    useEffect(() => {
        load();
    }, []);

    const onSelectClient = (id: string) => {
        setClientId(id);
        const found = clients.find((c) => String(c.id) === id);
        if (found) {
            setCurrencyCode(found.currency_code);
            if (found.client_type === 'foreign_export') {
                setSupplyType('export_zero_rated');
                setExchangeRate(found.currency_code === 'USD' ? '135.50' : '1');
            } else {
                setSupplyType('domestic_taxable');
                setExchangeRate('1');
            }
        }
    };

    const submitDocument = async (e: React.FormEvent, postImmediately: boolean) => {
        e.preventDefault();
        setError(null);
        const payload = {
            client_id: Number(clientId),
            ...(docType === 'invoice' ? { invoice_date: docDate, post_immediately: postImmediately } : { quotation_date: docDate }),
            supply_type: supplyType,
            currency_code: currencyCode,
            exchange_rate: Number(exchangeRate),
            items: lines.map((l) => ({
                item_id: l.item_id ? Number(l.item_id) : null,
                description: l.description,
                quantity: Number(l.quantity),
                unit_price: Number(l.unit_price),
                discount_amount: Number(l.discount_amount || 0),
                tax_rate_id: l.tax_rate_id ? Number(l.tax_rate_id) : null,
            })),
        };
        try {
            await apiRequest(docType === 'invoice' ? '/sales-invoices' : '/quotations', {
                method: 'POST',
                body: JSON.stringify(payload),
            });
            setLines([{ item_id: '', description: '', quantity: '1', unit_price: '0', discount_amount: '0', tax_rate_id: '' }]);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save sales document');
        }
    };

    const postInvoice = async (id: number) => {
        setError(null);
        try {
            await apiRequest(`/sales-invoices/${id}/post`, { method: 'POST' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post invoice');
        }
    };

    const reverseInvoice = async (id: number) => {
        const reason = window.prompt('Reason for reversing posted invoice:');
        if (!reason) return;
        setError(null);
        try {
            await apiRequest(`/sales-invoices/${id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: new Date().toISOString().slice(0, 10), reason }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reverse invoice');
        }
    };

    const issueCreditNote = async (inv: InvoiceRow) => {
        const reason = window.prompt(`Credit note reason for ${inv.invoice_number}:`);
        if (!reason) return;
        const amountStr = window.prompt('Credit note taxable/base amount (before VAT):', inv.taxable_amount);
        if (!amountStr) return;
        setError(null);
        try {
            await apiRequest('/credit-notes', {
                method: 'POST',
                body: JSON.stringify({
                    sales_invoice_id: inv.id,
                    note_date: new Date().toISOString().slice(0, 10),
                    reason,
                    items: [{ description: reason, quantity: 1, unit_price: Number(amountStr) }],
                }),
            });
            setTab('credit_notes');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to issue credit note');
        }
    };

    const convertQuotation = async (id: number) => {
        setError(null);
        try {
            await apiRequest(`/quotations/${id}/convert`, {
                method: 'POST',
                body: JSON.stringify({ invoice_date: new Date().toISOString().slice(0, 10) }),
            });
            setTab('invoices');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to convert quotation');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Sales Quotations, Invoices & Credit Notes"
                subtitle="Nepal 13% VAT domestic billing, 0% zero-rated software exports, and Rule 20 credit notes."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Sales registers"
                items={[
                    { key: 'invoices', label: 'Invoices', count: invoices.length },
                    { key: 'quotations', label: 'Quotations', count: quotations.length },
                    { key: 'credit_notes', label: 'Credit Notes', count: creditNotes.length },
                    ...(canViewShared
                        ? [{ key: 'shared_bills' as const, label: 'Quick Shared Bills', count: sharedBills.length }]
                        : []),
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canCreate && tab !== 'credit_notes' && tab !== 'shared_bills' && (
                <form onSubmit={(e) => submitDocument(e, false)} className="card space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="chead mb-0">
                            <h2>Create Sales Document</h2>
                            <p>Issue a tax invoice or draft quotation with automatic VAT calculation.</p>
                        </div>
                        <select
                            value={docType}
                            onChange={(e) => setDocType(e.target.value as 'invoice' | 'quotation')}
                            className="select select--sm"
                        >
                            <option value="invoice">Sales Invoice</option>
                            <option value="quotation">Sales Quotation</option>
                        </select>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-5 gap-3 items-start">
                        <select
                            required
                            value={clientId}
                            onChange={(e) => onSelectClient(e.target.value)}
                            className="select md:col-span-2"
                        >
                            <option value="">Select Client</option>
                            {clients.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name} ({c.currency_code})
                                </option>
                            ))}
                        </select>
                        <DualDateInput
                            required
                            value={docDate}
                            onChange={setDocDate}
                            ariaLabel={docType === 'invoice' ? 'Invoice date' : 'Quotation date'}
                        />
                        <select
                            value={supplyType}
                            onChange={(e) => setSupplyType(e.target.value as typeof supplyType)}
                            className="select"
                        >
                            <option value="domestic_taxable">Domestic Taxable (13% VAT)</option>
                            <option value="export_zero_rated">Export Zero-Rated (0% VAT)</option>
                            <option value="exempt">VAT Exempt</option>
                        </select>
                        <div className="grid grid-cols-2 gap-2">
                            <input
                                value={currencyCode}
                                onChange={(e) => setCurrencyCode(e.target.value.toUpperCase())}
                                maxLength={3}
                                className="input font-mono"
                            />
                            <input
                                type="number"
                                step="0.0001"
                                value={exchangeRate}
                                onChange={(e) => setExchangeRate(e.target.value)}
                                className="input font-mono"
                                title="FX Rate to NPR"
                            />
                        </div>
                    </div>

                    <div className="space-y-2">
                        {lines.map((line, idx) => (
                            <div key={idx} className="grid grid-cols-1 md:grid-cols-6 gap-2">
                                <select
                                    value={line.item_id}
                                    onChange={(e) => {
                                        const copy = [...lines];
                                        copy[idx].item_id = e.target.value;
                                        const found = items.find((it) => String(it.id) === e.target.value);
                                        if (found) {
                                            copy[idx].description = found.name;
                                            copy[idx].unit_price = found.default_sale_price;
                                        }
                                        setLines(copy);
                                    }}
                                    className="select select--sm"
                                >
                                    <option value="">Custom Line / Item</option>
                                    {items.map((it) => (
                                        <option key={it.id} value={it.id}>
                                            {it.sku} — {it.name}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    required
                                    placeholder="Description"
                                    value={line.description}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].description = e.target.value;
                                        setLines(c);
                                    }}
                                    className="input input--sm md:col-span-2"
                                />
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    placeholder="Qty"
                                    value={line.quantity}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].quantity = e.target.value;
                                        setLines(c);
                                    }}
                                    className="input input--sm text-right font-mono"
                                />
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="Unit Price"
                                    value={line.unit_price}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].unit_price = e.target.value;
                                        setLines(c);
                                    }}
                                    className="input input--sm text-right font-mono"
                                />
                                <select
                                    value={line.tax_rate_id}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].tax_rate_id = e.target.value;
                                        setLines(c);
                                    }}
                                    className="select select--sm"
                                >
                                    <option value="">Auto VAT</option>
                                    {taxRates.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.code} ({Number(t.rate)}%)
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ))}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <button
                            type="button"
                            onClick={() =>
                                setLines([
                                    ...lines,
                                    { item_id: '', description: '', quantity: '1', unit_price: '0', discount_amount: '0', tax_rate_id: '' },
                                ])
                            }
                            className="linkbtn text-[13px]"
                        >
                            + Add Line Item
                        </button>
                        <div className="flex gap-2">
                            <button type="submit" className="btn btn--sm">
                                Save Draft {docType === 'invoice' ? 'Invoice' : 'Quotation'}
                            </button>
                            {docType === 'invoice' && canPost && (
                                <button
                                    type="button"
                                    onClick={(e) => submitDocument(e as unknown as React.FormEvent, true)}
                                    className="btn btn--sm btn--primary"
                                >
                                    Create & Post Invoice
                                </button>
                            )}
                        </div>
                    </div>
                </form>
            )}

            {tab === 'invoices' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Invoice #</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th>Client</th>
                                    <th className="r hide-sm">Taxable / Export</th>
                                    <th className="r hide-sm">VAT</th>
                                    <th className="r">Grand Total</th>
                                    <th>Status</th>
                                    <th className="hide-sm">Payment</th>
                                    <th>Docs / Share</th>
                                    <th className="r">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoices.length === 0 ? (
                                    <tr>
                                        <td colSpan={10} className="text-center py-8 muted">
                                            No sales invoices yet.
                                        </td>
                                    </tr>
                                ) : (
                                    invoices.map((inv) => (
                                        <tr key={inv.id}>
                                            <td className="m-main font-mono">{inv.invoice_number}</td>
                                            <td className="muted hide-sm">
                                                {inv.invoice_date} <span className="opacity-70">({inv.bs_date})</span>
                                            </td>
                                            <td className="m-sub">{inv.client?.name}</td>
                                            <td className="r muted hide-sm font-mono">
                                                {formatMoney(Number(inv.taxable_amount) + Number(inv.zero_rated_amount), inv.currency_code)}
                                            </td>
                                            <td className="r muted hide-sm font-mono">{formatMoney(inv.vat_amount, inv.currency_code)}</td>
                                            <td className="r m-end bold font-mono">{formatMoney(inv.grand_total, inv.currency_code)}</td>
                                            <td className="m-tag">
                                                <span
                                                    className={`pill ${
                                                        inv.status === 'posted'
                                                            ? 'pill--info'
                                                            : inv.status === 'reversed'
                                                              ? 'pill--bad'
                                                              : 'pill--warn'
                                                    }`}
                                                >
                                                    {inv.status}
                                                </span>
                                            </td>
                                            <td className="hide-sm">
                                                <span
                                                    className={`pill ${
                                                        inv.payment_status === 'paid'
                                                            ? 'pill--good'
                                                            : inv.payment_status === 'partial'
                                                              ? 'pill--warn'
                                                              : 'pill--plain'
                                                    }`}
                                                >
                                                    {inv.payment_status.replace('_', ' ')}
                                                </span>
                                            </td>
                                            <td>
                                                <AttachmentCell
                                                    entityType="sales_invoice"
                                                    entityId={inv.id}
                                                    attachments={inv.attachments}
                                                    canUpload={canCreate}
                                                    canShare={canShare}
                                                    shareContext={{
                                                        title: `Sales Invoice ${inv.invoice_number}`,
                                                        defaultRecipientName: inv.client?.name,
                                                        defaultRecipientEmail: inv.client?.email,
                                                    }}
                                                    onUploaded={load}
                                                />
                                            </td>
                                            <td className="r m-act space-x-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        apiRequest<{ data: typeof printInvoice }>(`/sales-invoices/${inv.id}`)
                                                            .then((r) => setPrintInvoice(r.data))
                                                            .catch(() => {})
                                                    }
                                                    className="btn btn--sm"
                                                    title="Print IRD Tax Invoice"
                                                >
                                                    <Printer className="w-3.5 h-3.5" /> Tax Invoice
                                                </button>
                                                {inv.status === 'draft' && canPost && (
                                                    <button type="button" onClick={() => postInvoice(inv.id)} className="btn btn--sm btn--primary">
                                                        Post
                                                    </button>
                                                )}
                                                {inv.status === 'posted' && canPost && (
                                                    <button type="button" onClick={() => issueCreditNote(inv)} className="btn btn--sm">
                                                        Credit Note
                                                    </button>
                                                )}
                                                {inv.status === 'posted' && canReverse && Number(inv.paid_amount) === 0 && Number(inv.credited_amount) === 0 && (
                                                    <button type="button" onClick={() => reverseInvoice(inv.id)} className="btn btn--sm btn--danger">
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

            {tab === 'quotations' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Quotation #</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th>Client</th>
                                    <th className="r">Total</th>
                                    <th>Status</th>
                                    <th className="r">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {quotations.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="text-center py-8 muted">
                                            No quotations yet.
                                        </td>
                                    </tr>
                                ) : (
                                    quotations.map((q) => (
                                        <tr key={q.id}>
                                            <td className="m-main font-mono">{q.quotation_number}</td>
                                            <td className="muted hide-sm">
                                                {q.quotation_date} ({q.bs_date})
                                            </td>
                                            <td className="m-sub">{q.client?.name}</td>
                                            <td className="r m-end bold font-mono">{formatMoney(q.grand_total, q.currency_code)}</td>
                                            <td className="m-tag">
                                                <span className={`pill ${q.status === 'converted' ? 'pill--good' : 'pill--plain'}`}>
                                                    {q.status}
                                                </span>
                                            </td>
                                            <td className="r m-act">
                                                {q.status !== 'converted' && canCreate && (
                                                    <button type="button" onClick={() => convertQuotation(q.id)} className="btn btn--sm">
                                                        Convert to Invoice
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

            {tab === 'credit_notes' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Credit Note #</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th className="hide-sm">Ref Invoice</th>
                                    <th>Client</th>
                                    <th className="hide-sm">Reason</th>
                                    <th className="r hide-sm">VAT Adjusted</th>
                                    <th className="r">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {creditNotes.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="text-center py-8 muted">
                                            No credit notes issued yet.
                                        </td>
                                    </tr>
                                ) : (
                                    creditNotes.map((cn) => (
                                        <tr key={cn.id}>
                                            <td className="m-main font-mono">{cn.credit_note_number}</td>
                                            <td className="muted hide-sm">
                                                {cn.note_date} ({cn.bs_date})
                                            </td>
                                            <td className="muted font-mono hide-sm">{cn.sales_invoice?.invoice_number}</td>
                                            <td className="m-sub">{cn.client?.name}</td>
                                            <td className="muted hide-sm">{cn.reason}</td>
                                            <td className="r muted hide-sm font-mono">{formatMoney(cn.vat_amount, cn.currency_code)}</td>
                                            <td className="r m-end bold font-mono">{formatMoney(cn.grand_total, cn.currency_code)}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'shared_bills' && canViewShared && (
                <div className="space-y-4">
                    {canShare && <QuickSharedBillForm clients={clients} onCreated={load} />}
                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Title / Ref</th>
                                        <th>Client / Recipient</th>
                                        <th className="hide-sm">Date (BS / AD)</th>
                                        <th className="r">Amount (NPR)</th>
                                        <th>Bill & Client Share</th>
                                        <th className="r">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {sharedBills.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="text-center py-8 muted">
                                                No standalone shared bills uploaded yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        sharedBills.map((sb) => (
                                            <tr key={sb.id}>
                                                <td>
                                                    <div className="bold">{sb.title}</div>
                                                    {sb.reference_no && (
                                                        <div className="text-xs font-mono muted">{sb.reference_no}</div>
                                                    )}
                                                </td>
                                                <td>
                                                    <div>{sb.recipient_name}</div>
                                                    {sb.recipient_email && (
                                                        <div className="text-xs muted">{sb.recipient_email}</div>
                                                    )}
                                                </td>
                                                <td className="hide-sm font-mono text-xs muted">
                                                    {sb.bs_date ? `${sb.bs_date} (${sb.bill_date})` : '—'}
                                                </td>
                                                <td className="r font-mono">
                                                    {sb.amount_npr ? formatMoney(sb.amount_npr, 'NPR') : '—'}
                                                </td>
                                                <td>
                                                    <AttachmentCell
                                                        entityType="shared_bill"
                                                        entityId={sb.id}
                                                        attachments={sb.attachments}
                                                        canUpload={canShare}
                                                        canShare={canShare}
                                                        shareContext={{
                                                            title: sb.title,
                                                            defaultRecipientName: sb.recipient_name,
                                                            defaultRecipientEmail: sb.recipient_email,
                                                        }}
                                                        onUploaded={load}
                                                    />
                                                </td>
                                                <td className="r">
                                                    {canShare && sb.can_delete && (
                                                        <button
                                                            type="button"
                                                            onClick={async () => {
                                                                if (
                                                                    !window.confirm(
                                                                        `Delete standalone shared bill "${sb.title}"?`
                                                                    )
                                                                ) {
                                                                    return;
                                                                }
                                                                await apiRequest(`/shared-bills/${sb.id}`, {
                                                                    method: 'DELETE',
                                                                });
                                                                load();
                                                            }}
                                                            className="btn btn--sm btn--danger"
                                                        >
                                                            <Trash2 className="w-3.5 h-3.5" />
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
                </div>
            )}

            {printInvoice && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50 overflow-y-auto">
                    <div className="card max-w-3xl w-full space-y-4">
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="text-[11px] uppercase tracking-wider muted">
                                    {printInvoice.invoice.supply_type === 'domestic_taxable' ? 'TAX INVOICE (कर विजक)' : 'INVOICE'}
                                </div>
                                <h3 className="text-[18px] font-bold">{printInvoice.company?.legal_name}</h3>
                                <div className="text-[12.5px] muted">
                                    {printInvoice.company?.address_line_1}, {printInvoice.company?.city} · PAN/VAT:{' '}
                                    <strong className="font-mono">{printInvoice.company?.vat_number || printInvoice.company?.pan_number}</strong>
                                </div>
                            </div>
                            <div className="flex gap-2 no-print">
                                <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                                    <Printer className="w-3.5 h-3.5" /> Print / Save PDF
                                </button>
                                <button type="button" onClick={() => setPrintInvoice(null)} className="btn btn--sm">
                                    Close
                                </button>
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-4 text-[13px]">
                            <div>
                                <div className="muted text-[11.5px]">Buyer / Customer</div>
                                <div className="bold">{printInvoice.invoice.client?.name}</div>
                                <div className="muted">{printInvoice.invoice.client?.address || printInvoice.invoice.client?.city || 'Nepal'}</div>
                                <div className="font-mono text-[12.5px]">
                                    Buyer PAN/VAT: {printInvoice.invoice.client?.vat_number || printInvoice.invoice.client?.pan_number || 'N/A'}
                                </div>
                            </div>
                            <div className="text-right font-mono text-[12.5px]">
                                <div>
                                    <strong>Invoice #:</strong> {printInvoice.invoice.invoice_number}
                                </div>
                                <div>
                                    <strong>Date (BS):</strong> {printInvoice.invoice.bs_date}
                                </div>
                                <div>
                                    <strong>Date (AD):</strong> {printInvoice.invoice.invoice_date}
                                </div>
                                <div>
                                    <strong>Currency:</strong> {printInvoice.invoice.currency_code}
                                </div>
                            </div>
                        </div>

                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th>S.N.</th>
                                        <th>Particulars / Description</th>
                                        <th className="r">Qty</th>
                                        <th className="r">Rate</th>
                                        <th className="r">Taxable</th>
                                        <th className="r">VAT (13%)</th>
                                        <th className="r">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {printInvoice.invoice.items?.map((it, idx) => (
                                        <tr key={it.id}>
                                            <td className="font-mono">{idx + 1}</td>
                                            <td>{it.description}</td>
                                            <td className="r font-mono">{it.quantity}</td>
                                            <td className="r font-mono">{formatMoney(it.unit_price, printInvoice.invoice.currency_code)}</td>
                                            <td className="r font-mono">{formatMoney(it.taxable_amount, printInvoice.invoice.currency_code)}</td>
                                            <td className="r font-mono">{formatMoney(it.vat_amount, printInvoice.invoice.currency_code)}</td>
                                            <td className="r font-mono bold">{formatMoney(it.line_total, printInvoice.invoice.currency_code)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="flex flex-wrap justify-between items-end gap-4 pt-2 border-t border-[var(--line)] text-[13px]">
                            <div className="max-w-md">
                                <div className="muted text-[11.5px]">Amount in Words</div>
                                <div className="bold">{amountToNprWords(printInvoice.invoice.base_grand_total)}</div>
                                <div className="mt-6 pt-2 border-t border-dashed border-[var(--line)] text-[11.5px] muted">
                                    Authorized Signatory — {printInvoice.company?.legal_name}
                                </div>
                            </div>
                            <div className="space-y-1 text-right font-mono min-w-[220px]">
                                <div>Taxable: {formatMoney(printInvoice.invoice.taxable_amount, printInvoice.invoice.currency_code)}</div>
                                <div>Output VAT: {formatMoney(printInvoice.invoice.vat_amount, printInvoice.invoice.currency_code)}</div>
                                <div className="text-[15px] bold pt-1 border-t border-[var(--line)]">
                                    Grand Total: {formatMoney(printInvoice.invoice.grand_total, printInvoice.invoice.currency_code)}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
