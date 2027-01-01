import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Building2, FileText, Printer, Receipt, Trash2, UserCheck, X } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { QuickSharedBillForm } from '../components/QuickSharedBillForm';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { adToBs } from '../lib/bikramSambat';
import { amountToNprWords } from '../lib/csv';
import { rateToSend, useExchangeRate } from '../lib/exchangeRate';
import { animateDrawerClose, animateDrawerOpen } from '../lib/motion';
import { AttachmentRecord, Client, CompanySetting, CurrencyList, ExchangeRate, Item, SharedBillRecord, TaxRate } from '../types';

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
    client?: {
        id: number;
        name: string;
        email?: string | null;
        pan_number?: string | null;
        vat_number?: string | null;
        address?: string | null;
        city?: string | null;
    };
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

interface SalesInvoiceItemDetail {
    id: number;
    description: string;
    quantity: string;
    unit?: string | null;
    unit_price: string;
    discount_amount: string;
    tax_name_snapshot?: string | null;
    tax_rate_snapshot?: string | null;
    tax_type_snapshot?: string | null;
    line_subtotal: string;
    tax_amount: string;
    line_total: string;
    base_line_subtotal?: string;
    base_tax_amount?: string;
    base_line_total?: string;
}

interface PrintInvoicePayload {
    invoice: InvoiceRow & {
        subtotal?: string;
        discount_total?: string;
        exempt_amount?: string;
        due_date?: string | null;
        tds_withheld_amount?: string;
        notes?: string | null;
        journal_entry?: { id: number; entry_number: string; status: string } | null;
        items?: SalesInvoiceItemDetail[];
    };
    company: CompanySetting | null;
}

export function SalesPage() {
    const { company: openCompany, hasPermission } = useAuth();
    const canCreate = hasPermission('sales.create');
    const canPost = hasPermission('sales.post');
    const canReverse = hasPermission('sales.reverse');
    const canShare = hasPermission('bills.share');
    const canViewShared = canShare || hasPermission('bills.view_archive');

    const [tab, setTab] = useState<'invoices' | 'quotations' | 'credit_notes' | 'shared_bills'>('invoices');
    const [clients, setClients] = useState<Client[]>([]);
    const [items, setItems] = useState<Item[]>([]);
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [exchangeRates, setExchangeRates] = useState<ExchangeRate[]>([]);
    const [company, setCompany] = useState<CompanySetting | null>(null);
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
    const [exchangeRate, setExchangeRate] = useExchangeRate(exchangeRates, currencyCode, docDate);
    const [lines, setLines] = useState<SalesLineForm[]>([
        { item_id: '', description: '', quantity: '1', unit_price: '', discount_amount: '', tax_rate_id: '' },
    ]);
    const [printInvoice, setPrintInvoice] = useState<PrintInvoicePayload | null>(null);
    const [invoiceDrawerLoading, setInvoiceDrawerLoading] = useState(false);
    const drawerRef = useRef<HTMLElement>(null);
    const scrimRef = useRef<HTMLDivElement>(null);

    const openInvoiceDrawer = (inv: InvoiceRow) => {
        setPrintInvoice({ invoice: inv, company });
        setInvoiceDrawerLoading(true);
        apiRequest<{ data: PrintInvoicePayload }>(`/sales-invoices/${inv.id}`)
            .then((r) => setPrintInvoice(r.data))
            .catch(() => {})
            .finally(() => setInvoiceDrawerLoading(false));
    };

    const closeInvoiceDrawer = () => {
        animateDrawerClose(drawerRef.current, scrimRef.current, () => {
            setPrintInvoice(null);
            setInvoiceDrawerLoading(false);
        });
    };

    useEffect(() => {
        if (printInvoice) {
            animateDrawerOpen(drawerRef.current, scrimRef.current);
        }
    }, [printInvoice?.invoice.id]);

    useEffect(() => {
        if (!printInvoice) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') closeInvoiceDrawer();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [printInvoice]);

    const load = () => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data));
        apiRequest<{ data: Item[] }>('/items').then((r) => setItems(r.data));
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<CurrencyList>('/currencies').then((r) => setExchangeRates(r.exchange_rates)).catch(() => {});
        apiRequest<{ data: CompanySetting }>('/company-settings').then((r) => setCompany(r.data)).catch(() => {});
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
        setExchangeRate(null);
        const found = clients.find((c) => String(c.id) === id);
        if (found) {
            setCurrencyCode(found.currency_code);
            if (found.client_type === 'foreign_export') {
                setSupplyType('export_zero_rated');
            } else {
                setSupplyType('domestic_taxable');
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
            exchange_rate: rateToSend(exchangeRate),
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
            setLines([{ item_id: '', description: '', quantity: '1', unit_price: '', discount_amount: '', tax_rate_id: '' }]);
            setExchangeRate(null);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save sales document');
        }
    };

    const selectedClient = useMemo(
        () => clients.find((c) => String(c.id) === clientId) ?? null,
        [clients, clientId]
    );

    const previewSummary = useMemo(() => {
        const defaultStd = taxRates.find((t) => t.tax_type === 'vat_standard');
        const round2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;
        let subtotal = 0;
        let discountTotal = 0;
        let taxable = 0;
        let zeroRated = 0;
        let exempt = 0;
        let vatTotal = 0;

        const computedLines = lines.map((l) => {
            const qty = Math.max(0, Number(l.quantity) || 0);
            const ratePrice = Math.max(0, Number(l.unit_price) || 0);
            const disc = Math.max(0, Number(l.discount_amount) || 0);
            const gross = round2(qty * ratePrice);
            const net = Math.max(0, round2(gross - disc));

            const tr = l.tax_rate_id ? taxRates.find((t) => String(t.id) === l.tax_rate_id) : defaultStd;
            const ratePct =
                supplyType === 'domestic_taxable' && (!tr || tr.tax_type === 'vat_standard')
                    ? Number(tr?.rate ?? company?.default_vat_rate ?? 13)
                    : 0;
            const taxAmt = round2((net * ratePct) / 100);
            const lineTotal = round2(net + taxAmt);

            subtotal = round2(subtotal + gross);
            discountTotal = round2(discountTotal + disc);
            vatTotal = round2(vatTotal + taxAmt);

            if (supplyType === 'export_zero_rated' || tr?.tax_type === 'vat_zero') {
                zeroRated = round2(zeroRated + net);
            } else if (supplyType === 'exempt' || tr?.tax_type === 'vat_exempt') {
                exempt = round2(exempt + net);
            } else {
                taxable = round2(taxable + net);
            }

            return {
                description: l.description.trim() || 'Service / Item',
                qty,
                ratePrice,
                net,
                taxAmt,
                lineTotal,
            };
        });

        const grandTotal = round2(taxable + zeroRated + exempt + vatTotal);
        const fx = currencyCode === 'NPR' ? 1 : Math.max(0, Number(exchangeRate) || 0);
        const baseGrandTotalNpr = round2(grandTotal * fx);

        return {
            lines: computedLines,
            subtotal,
            discountTotal,
            taxable,
            zeroRated,
            exempt,
            vatTotal,
            grandTotal,
            fx,
            baseGrandTotalNpr,
            bsDate: adToBs(docDate)?.formatted ?? '—',
        };
    }, [lines, taxRates, supplyType, company, currencyCode, exchangeRate, docDate]);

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
                <div className="grid grid-cols-1 lg:grid-cols-[7fr_3fr] gap-5 items-start">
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
                        <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                            <div className="md:col-span-7">
                                <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                    Client / Buyer *
                                </label>
                                <select
                                    required
                                    value={clientId}
                                    onChange={(e) => onSelectClient(e.target.value)}
                                    className="select w-full"
                                >
                                    <option value="">Select Client / Customer</option>
                                    {clients.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name} ({c.currency_code})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="md:col-span-5">
                                <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                    {docType === 'invoice' ? 'Invoice Date (BS / AD) *' : 'Quotation Date (BS / AD) *'}
                                </label>
                                <DualDateInput
                                    required
                                    value={docDate}
                                    onChange={setDocDate}
                                    ariaLabel={docType === 'invoice' ? 'Invoice date' : 'Quotation date'}
                                />
                            </div>
                            <div className="md:col-span-6">
                                <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                    VAT / Supply Type
                                </label>
                                <select
                                    value={supplyType}
                                    onChange={(e) => setSupplyType(e.target.value as typeof supplyType)}
                                    className="select w-full"
                                >
                                    <option value="domestic_taxable">Domestic Taxable (13% VAT)</option>
                                    <option value="export_zero_rated">Export Zero-Rated (0% VAT)</option>
                                    <option value="exempt">VAT Exempt</option>
                                </select>
                            </div>
                            <div className="md:col-span-3">
                                <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                    Currency
                                </label>
                                <input
                                    value={currencyCode}
                                    onChange={(e) => setCurrencyCode(e.target.value.toUpperCase())}
                                    maxLength={3}
                                    placeholder="NPR"
                                    aria-label="Currency code"
                                    className="input font-mono text-center w-full"
                                />
                            </div>
                            <div className="md:col-span-3">
                                <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                    FX Rate (to NPR)
                                </label>
                                <input
                                    type="number"
                                    step="any"
                                    min="0.0001"
                                    value={exchangeRate}
                                    onChange={(e) => setExchangeRate(e.target.value)}
                                    disabled={currencyCode === 'NPR'}
                                    aria-label="Exchange rate to NPR"
                                    placeholder="Stored rate"
                                    className="input font-mono text-right w-full"
                                />
                            </div>
                        </div>

                        <div className="space-y-3">
                            {lines.map((line, idx) => (
                                <div
                                    key={idx}
                                    className="p-3 rounded-xl space-y-2.5"
                                    style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}
                                >
                                    <div className="grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end">
                                        <div className="md:col-span-4">
                                            <label className="block text-[11px] font-semibold mb-1 muted">Catalog Item</label>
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
                                                className="select select--sm w-full"
                                            >
                                                <option value="">Custom Line / Service</option>
                                                {items.map((it) => (
                                                    <option key={it.id} value={it.id}>
                                                        {it.sku} — {it.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="md:col-span-8">
                                            <label className="block text-[11px] font-semibold mb-1 muted">
                                                Service / Product Description *
                                            </label>
                                            <input
                                                required
                                                placeholder="e.g. Web Hosting and Email Services"
                                                value={line.description}
                                                onChange={(e) => {
                                                    const c = [...lines];
                                                    c[idx].description = e.target.value;
                                                    setLines(c);
                                                }}
                                                className="input input--sm w-full"
                                            />
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-2 md:grid-cols-12 gap-2.5 items-end">
                                        <div className="md:col-span-2">
                                            <label className="block text-[11px] font-semibold mb-1 muted">Qty *</label>
                                            <input
                                                required
                                                type="number"
                                                step="0.01"
                                                min="0.01"
                                                placeholder="1"
                                                value={line.quantity}
                                                onChange={(e) => {
                                                    const c = [...lines];
                                                    c[idx].quantity = e.target.value;
                                                    setLines(c);
                                                }}
                                                className="input input--sm text-right font-mono w-full"
                                            />
                                        </div>
                                        <div className="md:col-span-4">
                                            <label className="block text-[11px] font-semibold mb-1 muted">
                                                Unit Price (Before VAT) *
                                            </label>
                                            <input
                                                required
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="e.g. 8000"
                                                value={line.unit_price}
                                                onChange={(e) => {
                                                    const c = [...lines];
                                                    c[idx].unit_price = e.target.value;
                                                    setLines(c);
                                                }}
                                                className="input input--sm text-right font-mono w-full"
                                            />
                                        </div>
                                        <div className="md:col-span-2">
                                            <label className="block text-[11px] font-semibold mb-1 muted">Discount</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="0.00"
                                                value={line.discount_amount}
                                                onChange={(e) => {
                                                    const c = [...lines];
                                                    c[idx].discount_amount = e.target.value;
                                                    setLines(c);
                                                }}
                                                className="input input--sm text-right font-mono w-full"
                                            />
                                        </div>
                                        <div className={lines.length > 1 ? 'md:col-span-3' : 'md:col-span-4'}>
                                            <label className="block text-[11px] font-semibold mb-1 muted">Tax Rate</label>
                                            <select
                                                value={line.tax_rate_id}
                                                onChange={(e) => {
                                                    const c = [...lines];
                                                    c[idx].tax_rate_id = e.target.value;
                                                    setLines(c);
                                                }}
                                                className="select select--sm w-full"
                                            >
                                                <option value="">Auto VAT (13%)</option>
                                                {taxRates.map((t) => (
                                                    <option key={t.id} value={t.id}>
                                                        {t.code} ({Number(t.rate)}%)
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        {lines.length > 1 && (
                                            <div className="md:col-span-1 flex justify-end">
                                                <button
                                                    type="button"
                                                    onClick={() => setLines(lines.filter((_, i) => i !== idx))}
                                                    className="btn btn--sm btn--danger"
                                                    title="Remove line"
                                                >
                                                    <Trash2 className="w-3.5 h-3.5" />
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <button
                                type="button"
                                onClick={() =>
                                    setLines([
                                        ...lines,
                                        { item_id: '', description: '', quantity: '1', unit_price: '', discount_amount: '', tax_rate_id: '' },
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

                    {/* 30% Live Nepal VAT Tax Invoice Preview */}
                    <aside className="card space-y-3 text-[12.5px]">
                        <div className="border-b border-[var(--line)] pb-2.5 flex items-start justify-between gap-2">
                            <div>
                                <div className="text-[10.5px] uppercase tracking-wider muted font-semibold">
                                    {docType === 'quotation'
                                        ? 'QUOTATION PREVIEW'
                                        : supplyType === 'domestic_taxable'
                                          ? 'TAX INVOICE (कर विजक)'
                                          : supplyType === 'export_zero_rated'
                                            ? 'EXPORT INVOICE (0%)'
                                            : 'EXEMPT INVOICE'}
                                </div>
                                <div className="font-bold text-[14px] leading-snug mt-0.5">
                                    {openCompany?.legal_name ?? openCompany?.company_name}
                                </div>
                                <div className="muted text-[11px] font-mono">
                                    PAN/VAT: {openCompany?.vat_number || openCompany?.pan_number || '—'}
                                </div>
                            </div>
                            <span className="pill pill--plain font-mono shrink-0">{currencyCode}</span>
                        </div>

                        <div className="grid grid-cols-2 gap-2 text-[11.5px] border-b border-[var(--line)] pb-2.5">
                            <div>
                                <div className="muted">Buyer / Customer</div>
                                <div className="font-semibold truncate">{selectedClient?.name ?? 'Select a client'}</div>
                                <div className="muted font-mono">
                                    PAN: {selectedClient?.vat_number || selectedClient?.pan_number || '—'}
                                </div>
                            </div>
                            <div className="text-right font-mono">
                                <div className="muted">BS: {previewSummary.bsDate}</div>
                                <div className="muted">AD: {docDate}</div>
                                {currencyCode !== 'NPR' && <div className="muted">FX: {previewSummary.fx || '—'}</div>}
                            </div>
                        </div>

                        <div className="space-y-1.5 border-b border-[var(--line)] pb-2.5">
                            <div className="flex justify-between text-[11px] uppercase tracking-wide muted font-semibold">
                                <span>Particulars</span>
                                <span>Amount</span>
                            </div>
                            {previewSummary.lines.map((l, i) => (
                                <div key={i} className="flex justify-between gap-2 text-[12px]">
                                    <div className="truncate">
                                        <span>{l.description}</span>
                                        <span className="muted font-mono ml-1 text-[11px]">
                                            ({l.qty} × {formatMoney(l.ratePrice, '')})
                                        </span>
                                    </div>
                                    <span className="font-mono shrink-0">{formatMoney(l.net, '')}</span>
                                </div>
                            ))}
                        </div>

                        <div className="space-y-1.5 text-[12.5px]">
                            <div className="flex justify-between">
                                <span className="muted">Subtotal</span>
                                <span className="font-mono">{formatMoney(previewSummary.subtotal, currencyCode)}</span>
                            </div>
                            {previewSummary.discountTotal > 0 && (
                                <div className="flex justify-between">
                                    <span className="muted">Discount</span>
                                    <span className="font-mono">-{formatMoney(previewSummary.discountTotal, currencyCode)}</span>
                                </div>
                            )}
                            {previewSummary.taxable > 0 && (
                                <div className="flex justify-between">
                                    <span className="muted">Taxable Amount</span>
                                    <span className="font-mono">{formatMoney(previewSummary.taxable, currencyCode)}</span>
                                </div>
                            )}
                            {previewSummary.zeroRated > 0 && (
                                <div className="flex justify-between">
                                    <span className="muted">Zero-Rated Export (0%)</span>
                                    <span className="font-mono">{formatMoney(previewSummary.zeroRated, currencyCode)}</span>
                                </div>
                            )}
                            {previewSummary.exempt > 0 && (
                                <div className="flex justify-between">
                                    <span className="muted">VAT Exempt</span>
                                    <span className="font-mono">{formatMoney(previewSummary.exempt, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex justify-between">
                                <span className="muted">VAT (13%)</span>
                                <span className="font-mono">{formatMoney(previewSummary.vatTotal, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between items-baseline pt-2 border-t border-[var(--line)] text-[14px] font-bold">
                                <span>Grand Total</span>
                                <span className="font-mono">{formatMoney(previewSummary.grandTotal, currencyCode)}</span>
                            </div>
                            {currencyCode !== 'NPR' && (
                                <div className="flex justify-between text-[11.5px] muted">
                                    <span>NPR Equivalent</span>
                                    <span className="font-mono">
                                        {previewSummary.fx ? formatMoney(previewSummary.baseGrandTotalNpr, 'NPR') : '—'}
                                    </span>
                                </div>
                            )}
                        </div>

                        {previewSummary.baseGrandTotalNpr > 0 && (
                            <div className="pt-2 border-t border-dashed border-[var(--line)] text-[11px] muted leading-snug">
                                <span className="font-semibold">In Words: </span>
                                {amountToNprWords(previewSummary.baseGrandTotalNpr)}
                            </div>
                        )}
                    </aside>
                </div>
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
                                            <td className="m-main font-mono">
                                                <button
                                                    type="button"
                                                    onClick={() => openInvoiceDrawer(inv)}
                                                    className="font-semibold hover:underline cursor-pointer"
                                                    style={{ color: 'var(--accent-text)' }}
                                                >
                                                    {inv.invoice_number}
                                                </button>
                                            </td>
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
                                                            : inv.payment_status === 'partially_paid' || inv.payment_status === 'partial'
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
                                                    onClick={() => openInvoiceDrawer(inv)}
                                                    className="btn btn--sm"
                                                    title="Open Tax Invoice Drawer"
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

            {printInvoice && (() => {
                const inv = printInvoice.invoice;
                const seller = printInvoice.company;
                const currency = inv.currency_code || 'NPR';
                const paidAmt = Number(inv.paid_amount || 0);
                const creditedAmt = Number(inv.credited_amount || 0);
                const grandAmt = Number(inv.grand_total || 0);
                const balanceDue = Math.max(0, grandAmt - paidAmt - creditedAmt);
                const fxRate = Number(inv.exchange_rate || 1);
                const supplyBadge =
                    inv.supply_type === 'domestic_taxable'
                        ? 'TAX INVOICE (कर विजक)'
                        : inv.supply_type === 'export_zero_rated'
                          ? 'EXPORT INVOICE (0% ZERO-RATED)'
                          : 'VAT EXEMPT INVOICE';

                return (
                    <>
                        <div ref={scrimRef} className="scrim no-print" onClick={closeInvoiceDrawer} />
                        <aside
                            ref={drawerRef}
                            className="drawer drawer--xl drawer--printable"
                            role="dialog"
                            aria-label={`Tax Invoice ${inv.invoice_number}`}
                        >
                            <div className="drawer__grab no-print" />

                            {/* Sticky Drawer Header */}
                            <div
                                className="px-6 py-4 border-b flex flex-wrap items-start justify-between gap-4"
                                style={{ borderColor: 'var(--line)' }}
                            >
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2 mb-1.5">
                                        <span className="pill pill--info">
                                            <Receipt className="w-3 h-3" />
                                            <span>{supplyBadge}</span>
                                        </span>
                                        <span className="kbd font-mono">{inv.invoice_number}</span>
                                        <span
                                            className={`pill uppercase ${
                                                inv.status === 'posted'
                                                    ? 'pill--good'
                                                    : inv.status === 'reversed'
                                                      ? 'pill--bad'
                                                      : 'pill--warn'
                                            }`}
                                        >
                                            {inv.status}
                                        </span>
                                        <span
                                            className={`pill uppercase ${
                                                inv.payment_status === 'paid'
                                                    ? 'pill--good'
                                                    : inv.payment_status === 'partially_paid' || inv.payment_status === 'partial'
                                                      ? 'pill--warn'
                                                      : 'pill--plain'
                                            }`}
                                        >
                                            {inv.payment_status.replace('_', ' ')}
                                        </span>
                                    </div>
                                    <h2 className="drawer__title">{inv.client?.name || seller?.legal_name || 'Tax Invoice'}</h2>
                                    <div className="text-[12.5px] mt-0.5" style={{ color: 'var(--muted)' }}>
                                        Issued by <strong style={{ color: 'var(--ink-2)' }}>{seller?.legal_name}</strong> · PAN/VAT{' '}
                                        <span className="font-mono">{seller?.vat_number || seller?.pan_number || '—'}</span>
                                    </div>
                                </div>

                                <div className="flex items-center gap-2 no-print">
                                    <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                                        <Printer className="w-3.5 h-3.5" /> Print / Save PDF
                                    </button>
                                    <button type="button" onClick={closeInvoiceDrawer} className="ibtn ibtn--sm" aria-label="Close tax invoice">
                                        <X className="w-4 h-4" />
                                    </button>
                                </div>
                            </div>

                            {/* Managed Scrollable Drawer Body */}
                            <div className="drawer__body flex-1 overflow-y-auto p-6 space-y-5">
                                {/* 1. Hero & Key Metadata */}
                                <div className="drawer-item card" style={{ background: 'var(--card-2)' }}>
                                    <div className="flex flex-wrap items-end justify-between gap-4">
                                        <div>
                                            <div className="section-label">Invoice Grand Total</div>
                                            <div className="hero-fig mt-1">{formatMoney(inv.grand_total, currency)}</div>
                                            <div className="text-[12px] mt-1 font-medium font-mono" style={{ color: 'var(--muted)' }}>
                                                {Number(inv.taxable_amount) > 0 && (
                                                    <span>Taxable {formatMoney(inv.taxable_amount, currency)}</span>
                                                )}
                                                {Number(inv.zero_rated_amount) > 0 && (
                                                    <span>Zero-Rated {formatMoney(inv.zero_rated_amount, currency)}</span>
                                                )}
                                                {Number(inv.exempt_amount || 0) > 0 && (
                                                    <span>Exempt {formatMoney(inv.exempt_amount || 0, currency)}</span>
                                                )}
                                                <span> · Output VAT {formatMoney(inv.vat_amount, currency)}</span>
                                                {currency !== 'NPR' && (
                                                    <span> · {formatMoney(inv.base_grand_total, 'NPR')}</span>
                                                )}
                                            </div>
                                        </div>
                                        <div className="text-right text-[12.5px]">
                                            <div className="font-semibold font-mono" style={{ color: 'var(--ink)' }}>
                                                {inv.bs_date} BS
                                            </div>
                                            <div className="font-mono" style={{ color: 'var(--muted)' }}>
                                                {inv.invoice_date} AD
                                            </div>
                                            {inv.due_date && (
                                                <div className="text-[11.5px] font-mono mt-0.5" style={{ color: 'var(--muted)' }}>
                                                    Due: {inv.due_date}
                                                </div>
                                            )}
                                        </div>
                                    </div>

                                    <div
                                        className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-4 pt-3 border-t text-[12.5px]"
                                        style={{ borderColor: 'var(--line)' }}
                                    >
                                        <div>
                                            <div className="section-label">VAT Period</div>
                                            <div className="font-semibold mt-0.5 font-mono">{inv.vat_period}</div>
                                        </div>
                                        <div>
                                            <div className="section-label">Currency / FX</div>
                                            <div className="font-semibold mt-0.5 font-mono">
                                                {currency}
                                                {currency !== 'NPR' ? ` (@ ${fxRate.toFixed(2)})` : ''}
                                            </div>
                                        </div>
                                        <div>
                                            <div className="section-label">Payment Balance</div>
                                            <div className="font-semibold mt-0.5 font-mono">
                                                {balanceDue <= 0 ? 'Settled (0.00)' : `Due ${formatMoney(balanceDue, currency)}`}
                                            </div>
                                        </div>
                                        <div>
                                            <div className="section-label">Journal Entry</div>
                                            <div className="font-semibold mt-0.5 font-mono">
                                                {inv.journal_entry?.entry_number ?? (inv.status === 'draft' ? 'Unposted (Draft)' : '—')}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* 2. Seller & Buyer Party Cards */}
                                <div className="drawer-item grid grid-cols-1 sm:grid-cols-2 gap-3 text-[12.5px]">
                                    <div className="card space-y-1.5">
                                        <div className="flex items-center gap-1.5 section-label">
                                            <Building2 className="w-3.5 h-3.5" />
                                            <span>Seller / Supplier</span>
                                        </div>
                                        <div className="font-bold text-[14px]" style={{ color: 'var(--ink)' }}>
                                            {seller?.legal_name || seller?.company_name}
                                        </div>
                                        <div style={{ color: 'var(--muted)' }}>
                                            {[seller?.address_line_1, seller?.city, seller?.province].filter(Boolean).join(', ') || 'Nepal'}
                                        </div>
                                        <div className="font-mono text-[12px] pt-1" style={{ color: 'var(--ink-2)' }}>
                                            PAN / VAT: <strong>{seller?.vat_number || seller?.pan_number || '—'}</strong>
                                        </div>
                                        {(seller?.phone || seller?.email) && (
                                            <div className="text-[11.5px]" style={{ color: 'var(--muted)' }}>
                                                {[seller?.phone, seller?.email].filter(Boolean).join(' · ')}
                                            </div>
                                        )}
                                    </div>

                                    <div className="card space-y-1.5">
                                        <div className="flex items-center gap-1.5 section-label">
                                            <UserCheck className="w-3.5 h-3.5" />
                                            <span>Buyer / Customer</span>
                                        </div>
                                        <div className="font-bold text-[14px]" style={{ color: 'var(--ink)' }}>
                                            {inv.client?.name || '—'}
                                        </div>
                                        <div style={{ color: 'var(--muted)' }}>
                                            {inv.client?.address || inv.client?.city || 'Nepal'}
                                        </div>
                                        <div className="font-mono text-[12px] pt-1" style={{ color: 'var(--ink-2)' }}>
                                            Buyer PAN / VAT:{' '}
                                            <strong>{inv.client?.vat_number || inv.client?.pan_number || 'N/A'}</strong>
                                        </div>
                                        {inv.client?.email && (
                                            <div className="text-[11.5px]" style={{ color: 'var(--muted)' }}>
                                                {inv.client.email}
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* 3. Line Items & Tax Breakdown Table */}
                                <div className="drawer-item card card--flush">
                                    <div
                                        className="px-4 py-3 border-b flex items-center justify-between gap-2"
                                        style={{ borderColor: 'var(--line)' }}
                                    >
                                        <span className="section-label">Particulars & Tax Breakdown</span>
                                        <span className="pill pill--plain font-mono">
                                            {inv.items ? `${inv.items.length} item${inv.items.length === 1 ? '' : 's'}` : 'Loading...'}
                                        </span>
                                    </div>
                                    <div className="table-wrap">
                                        <table className="table table--tight">
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>Particulars / Description</th>
                                                    <th className="r">Qty</th>
                                                    <th className="r">Rate</th>
                                                    <th className="r">Taxable</th>
                                                    <th className="r">VAT</th>
                                                    <th className="r">Total</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {!inv.items ? (
                                                    <tr>
                                                        <td colSpan={7} className="text-center py-6 muted">
                                                            {invoiceDrawerLoading ? 'Loading invoice line items...' : 'No line items found.'}
                                                        </td>
                                                    </tr>
                                                ) : inv.items.length === 0 ? (
                                                    <tr>
                                                        <td colSpan={7} className="text-center py-6 muted">
                                                            No line items on this invoice.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    inv.items.map((it, idx) => {
                                                        const ratePct = Number(it.tax_rate_snapshot || 0);
                                                        const discount = Number(it.discount_amount || 0);
                                                        return (
                                                            <tr key={it.id}>
                                                                <td className="font-mono muted">{idx + 1}</td>
                                                                <td className="wrap">
                                                                    <div className="font-semibold" style={{ color: 'var(--ink)' }}>
                                                                        {it.description}
                                                                    </div>
                                                                    {(discount > 0 || it.tax_name_snapshot) && (
                                                                        <div className="text-[11px] font-medium mt-0.5" style={{ color: 'var(--muted)' }}>
                                                                            {it.tax_name_snapshot || (ratePct > 0 ? `${ratePct}% VAT` : '0% VAT')}
                                                                            {discount > 0 ? ` · Discount ${formatMoney(discount, currency)}` : ''}
                                                                        </div>
                                                                    )}
                                                                </td>
                                                                <td className="r font-mono">
                                                                    {Number(it.quantity).toLocaleString(undefined, { maximumFractionDigits: 4 })}
                                                                    {it.unit ? <span className="muted ml-1">{it.unit}</span> : null}
                                                                </td>
                                                                <td className="r font-mono">{formatMoney(it.unit_price, currency)}</td>
                                                                <td className="r font-mono">{formatMoney(it.line_subtotal, currency)}</td>
                                                                <td className="r font-mono">{formatMoney(it.tax_amount, currency)}</td>
                                                                <td className="r font-mono bold">{formatMoney(it.line_total, currency)}</td>
                                                            </tr>
                                                        );
                                                    })
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {/* 4. Summary Totals, Amount in Words & Signatory */}
                                <div className="drawer-item grid grid-cols-1 sm:grid-cols-12 gap-4 items-stretch">
                                    <div className="sm:col-span-7 card flex flex-col justify-between gap-4" style={{ background: 'var(--card-2)' }}>
                                        <div className="space-y-2.5">
                                            <div>
                                                <div className="section-label">Amount in Words</div>
                                                <div className="font-semibold text-[13px] mt-1 leading-snug" style={{ color: 'var(--ink)' }}>
                                                    {amountToNprWords(inv.base_grand_total)}
                                                </div>
                                            </div>
                                            {inv.notes && (
                                                <div className="pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                                                    <div className="section-label">Notes / Remarks</div>
                                                    <div className="text-[12px] mt-0.5" style={{ color: 'var(--ink-2)' }}>
                                                        {inv.notes}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                        <div
                                            className="pt-3 border-t border-dashed text-[11.5px]"
                                            style={{ borderColor: 'var(--line-2)', color: 'var(--muted)' }}
                                        >
                                            Authorized Signatory — {seller?.legal_name || seller?.company_name}
                                        </div>
                                    </div>

                                    <div className="sm:col-span-5 card space-y-2 text-[12.5px]">
                                        <div className="section-label mb-1">Tax & Payment Summary</div>
                                        {inv.subtotal !== undefined && (
                                            <div className="flex justify-between">
                                                <span style={{ color: 'var(--muted)' }}>Subtotal</span>
                                                <span className="font-mono">{formatMoney(inv.subtotal, currency)}</span>
                                            </div>
                                        )}
                                        {Number(inv.discount_total || 0) > 0 && (
                                            <div className="flex justify-between">
                                                <span style={{ color: 'var(--muted)' }}>Discount</span>
                                                <span className="font-mono">-{formatMoney(inv.discount_total || 0, currency)}</span>
                                            </div>
                                        )}
                                        {Number(inv.taxable_amount) > 0 && (
                                            <div className="flex justify-between">
                                                <span style={{ color: 'var(--muted)' }}>Taxable Amount</span>
                                                <span className="font-mono">{formatMoney(inv.taxable_amount, currency)}</span>
                                            </div>
                                        )}
                                        {Number(inv.zero_rated_amount) > 0 && (
                                            <div className="flex justify-between">
                                                <span style={{ color: 'var(--muted)' }}>Zero-Rated Export (0%)</span>
                                                <span className="font-mono">{formatMoney(inv.zero_rated_amount, currency)}</span>
                                            </div>
                                        )}
                                        {Number(inv.exempt_amount || 0) > 0 && (
                                            <div className="flex justify-between">
                                                <span style={{ color: 'var(--muted)' }}>VAT Exempt</span>
                                                <span className="font-mono">{formatMoney(inv.exempt_amount || 0, currency)}</span>
                                            </div>
                                        )}
                                        <div className="flex justify-between">
                                            <span style={{ color: 'var(--muted)' }}>Output VAT</span>
                                            <span className="font-mono">{formatMoney(inv.vat_amount, currency)}</span>
                                        </div>
                                        <div
                                            className="flex justify-between items-baseline pt-2 border-t text-[14px] font-bold"
                                            style={{ borderColor: 'var(--line)' }}
                                        >
                                            <span>Grand Total</span>
                                            <span className="font-mono">{formatMoney(inv.grand_total, currency)}</span>
                                        </div>
                                        {(paidAmt > 0 || creditedAmt > 0) && (
                                            <div className="pt-2 border-t space-y-1 text-[12px]" style={{ borderColor: 'var(--line)' }}>
                                                {paidAmt > 0 && (
                                                    <div className="flex justify-between">
                                                        <span style={{ color: 'var(--muted)' }}>Paid Received</span>
                                                        <span className="font-mono" style={{ color: 'var(--good)' }}>
                                                            {formatMoney(paidAmt, currency)}
                                                        </span>
                                                    </div>
                                                )}
                                                {creditedAmt > 0 && (
                                                    <div className="flex justify-between">
                                                        <span style={{ color: 'var(--muted)' }}>Credit Notes</span>
                                                        <span className="font-mono">{formatMoney(creditedAmt, currency)}</span>
                                                    </div>
                                                )}
                                                <div className="flex justify-between font-semibold">
                                                    <span style={{ color: 'var(--muted)' }}>Balance Due</span>
                                                    <span className="font-mono">{formatMoney(balanceDue, currency)}</span>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* 5. Compliance & Attachments Footer */}
                                {((inv.attachments && inv.attachments.length > 0) || Number(inv.tds_withheld_amount || 0) > 0) && (
                                    <div
                                        className="drawer-item card flex flex-wrap items-center justify-between gap-3 text-[12px] no-print"
                                        style={{ background: 'var(--card-2)' }}
                                    >
                                        {inv.attachments && inv.attachments.length > 0 && (
                                            <div className="flex items-center gap-2" style={{ color: 'var(--ink-2)' }}>
                                                <FileText className="w-4 h-4" style={{ color: 'var(--muted)' }} />
                                                <span>
                                                    <strong>{inv.attachments.length}</strong> supporting attachment
                                                    {inv.attachments.length === 1 ? '' : 's'} linked to this invoice
                                                </span>
                                            </div>
                                        )}
                                        {Number(inv.tds_withheld_amount || 0) > 0 && (
                                            <div className="font-mono" style={{ color: 'var(--muted)' }}>
                                                Client TDS Withheld: {formatMoney(inv.tds_withheld_amount || 0, 'NPR')}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        </aside>
                    </>
                );
            })()}
        </div>
    );
}
