import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Trash2, X } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { adToBs } from '../lib/bikramSambat';
import { rateToSend, useExchangeRate } from '../lib/exchangeRate';
import { animateDrawerClose, animateDrawerOpen } from '../lib/motion';
import { Account, AttachmentRecord, CurrencyList, ExchangeRate, Item, TaxRate, TdsCategory, Vendor } from '../types';

interface PurchaseLineForm {
    item_id: string;
    description: string;
    quantity: string;
    unit_price: string;
    tax_rate_id: string;
    vat_claimability: 'full' | 'partial' | 'none';
    claimable_ratio: string;
    expense_account_id: string;
}

interface PurchaseLineItemRow {
    id: number;
    description: string;
    quantity: string;
    unit?: string | null;
    unit_price: string;
    tax_name_snapshot?: string | null;
    tax_rate_snapshot?: string | null;
    vat_claimability: 'full' | 'partial' | 'none';
    claimable_ratio_snapshot?: string | null;
    line_subtotal: string;
    tax_amount: string;
    claimable_vat_amount: string;
    non_claimable_vat_amount: string;
    line_total: string;
    expense_account?: { id: number; code: string; name: string } | null;
}

interface PurchaseRow {
    id: number;
    bill_number: string;
    vendor_invoice_number: string;
    bill_date: string;
    bs_date: string;
    vat_period: string;
    due_date?: string | null;
    purchase_type: string;
    is_reverse_charge: boolean;
    customs_declaration_no?: string | null;
    currency_code: string;
    exchange_rate?: string;
    taxable_amount: string;
    exempt_amount?: string;
    input_vat_total: string;
    claimable_vat_amount: string;
    non_claimable_vat_amount: string;
    reverse_charge_vat_amount: string;
    tds_rate_snapshot?: string;
    tds_amount: string;
    grand_total?: string;
    net_payable_amount: string;
    base_net_payable_amount?: string;
    paid_amount: string;
    debited_amount: string;
    status: string;
    payment_status: string;
    notes?: string | null;
    vendor?: { id: number; code?: string; name: string; pan_number?: string | null; vendor_type?: string };
    tds_category?: { id: number; code: string; name: string; rate: string } | null;
    journal_entry?: { id: number; entry_number: string; status: string } | null;
    items?: PurchaseLineItemRow[];
    attachments?: AttachmentRecord[];
}

interface DebitNoteRow {
    id: number;
    debit_note_number: string;
    note_date: string;
    bs_date: string;
    reason: string;
    currency_code: string;
    claimable_vat_amount: string;
    grand_total: string;
    vendor?: { id: number; name: string };
    purchase_invoice?: { id: number; bill_number: string };
}

export function PurchasesPage() {
    const { hasPermission } = useAuth();
    const canCreate = hasPermission('purchases.create');
    const canPost = hasPermission('purchases.post');
    const canReverse = hasPermission('purchases.reverse');

    const [tab, setTab] = useState<'bills' | 'debit_notes'>('bills');
    const [vendors, setVendors] = useState<Vendor[]>([]);
    const [items, setItems] = useState<Item[]>([]);
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [exchangeRates, setExchangeRates] = useState<ExchangeRate[]>([]);
    const [tdsList, setTdsList] = useState<TdsCategory[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [bills, setBills] = useState<PurchaseRow[]>([]);
    const [debitNotes, setDebitNotes] = useState<DebitNoteRow[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [selectedBillId, setSelectedBillId] = useState<number | null>(null);
    const drawerRef = useRef<HTMLDivElement>(null);
    const scrimRef = useRef<HTMLDivElement>(null);

    const selectedBill = useMemo(
        () => bills.find((b) => b.id === selectedBillId) ?? null,
        [bills, selectedBillId]
    );

    useEffect(() => {
        if (selectedBillId !== null) {
            animateDrawerOpen(drawerRef.current, scrimRef.current);
        }
    }, [selectedBillId]);

    const closeDrawer = () => {
        animateDrawerClose(drawerRef.current, scrimRef.current, () => setSelectedBillId(null));
    };

    const [vendorId, setVendorId] = useState('');
    const [vendorInvoiceNo, setVendorInvoiceNo] = useState('');
    const [billDate, setBillDate] = useState(new Date().toISOString().slice(0, 10));
    const [purchaseType, setPurchaseType] = useState<'local' | 'import' | 'expense' | 'reverse_charge_service'>('local');
    const [isReverseCharge, setIsReverseCharge] = useState(false);
    const [currencyCode, setCurrencyCode] = useState('NPR');
    const [exchangeRate, setExchangeRate] = useExchangeRate(exchangeRates, currencyCode, billDate);
    const [tdsCategoryId, setTdsCategoryId] = useState('');
    const [lines, setLines] = useState<PurchaseLineForm[]>([
        { item_id: '', description: '', quantity: '1', unit_price: '', tax_rate_id: '', vat_claimability: 'full', claimable_ratio: '1', expense_account_id: '' },
    ]);

    const load = () => {
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: Item[] }>('/items').then((r) => setItems(r.data));
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<CurrencyList>('/currencies').then((r) => setExchangeRates(r.exchange_rates)).catch(() => {});
        apiRequest<{ data: TdsCategory[] }>('/tds-categories').then((r) => setTdsList(r.data));
        apiRequest<{ data: Account[] }>('/accounts').then((r) => setAccounts(r.data.filter((a) => a.type === 'expense' || a.type === 'asset')));
        apiRequest<{ data: PurchaseRow[] }>('/purchase-invoices').then((r) => setBills(r.data));
        apiRequest<{ data: DebitNoteRow[] }>('/debit-notes').then((r) => setDebitNotes(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const onSelectVendor = (id: string) => {
        setVendorId(id);
        setExchangeRate(null);
        const found = vendors.find((v) => String(v.id) === id);
        if (found) {
            setCurrencyCode(found.currency_code);
            setTdsCategoryId(found.default_tds_category_id ? String(found.default_tds_category_id) : '');
            if (found.is_non_resident) {
                setPurchaseType('reverse_charge_service');
                setIsReverseCharge(true);
            } else {
                setPurchaseType('local');
                setIsReverseCharge(false);
            }
        }
    };

    const submitBill = async (e: React.FormEvent, postImmediately: boolean) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/purchase-invoices', {
                method: 'POST',
                body: JSON.stringify({
                    vendor_id: Number(vendorId),
                    vendor_invoice_number: vendorInvoiceNo,
                    bill_date: billDate,
                    purchase_type: purchaseType,
                    is_reverse_charge: isReverseCharge,
                    currency_code: currencyCode,
                    exchange_rate: rateToSend(exchangeRate),
                    tds_category_id: tdsCategoryId ? Number(tdsCategoryId) : null,
                    post_immediately: postImmediately,
                    items: lines.map((l) => ({
                        item_id: l.item_id ? Number(l.item_id) : null,
                        description: l.description,
                        quantity: Number(l.quantity),
                        unit_price: Number(l.unit_price),
                        tax_rate_id: l.tax_rate_id ? Number(l.tax_rate_id) : null,
                        vat_claimability: l.vat_claimability,
                        claimable_ratio: Number(l.claimable_ratio),
                        expense_account_id: l.expense_account_id ? Number(l.expense_account_id) : null,
                    })),
                }),
            });
            setVendorInvoiceNo('');
            setLines([{ item_id: '', description: '', quantity: '1', unit_price: '', tax_rate_id: '', vat_claimability: 'full', claimable_ratio: '1', expense_account_id: '' }]);
            setExchangeRate(null);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save purchase bill');
        }
    };

    const selectedVendor = useMemo(
        () => vendors.find((v) => String(v.id) === vendorId) ?? null,
        [vendors, vendorId]
    );

    const billPreview = useMemo(() => {
        const defaultStd = taxRates.find((t) => t.tax_type === 'vat_standard');
        const round2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;
        let taxable = 0;
        let exempt = 0;
        let vatTotal = 0;
        let claimableVat = 0;
        let nonClaimableVat = 0;

        const computedLines = lines.map((l) => {
            const qty = Math.max(0, Number(l.quantity) || 0);
            const unitCost = Math.max(0, Number(l.unit_price) || 0);
            const net = round2(qty * unitCost);
            const tr = l.tax_rate_id ? taxRates.find((t) => String(t.id) === l.tax_rate_id) : defaultStd;
            const isStd = !tr || tr.tax_type === 'vat_standard' || isReverseCharge;
            const ratePct = isStd
                ? Number(isReverseCharge && tr && tr.tax_type !== 'vat_standard' ? defaultStd?.rate ?? 13 : tr?.rate ?? 13)
                : 0;
            const taxAmt = round2((net * ratePct) / 100);
            const ratio = l.vat_claimability === 'none' ? 0 : l.vat_claimability === 'partial' ? Number(l.claimable_ratio || 0.4) : 1;
            const claimVat = round2(taxAmt * ratio);
            const nonClaimVat = round2(taxAmt - claimVat);

            if (isStd) {
                taxable = round2(taxable + net);
            } else {
                exempt = round2(exempt + net);
            }
            vatTotal = round2(vatTotal + taxAmt);
            claimableVat = round2(claimableVat + claimVat);
            nonClaimableVat = round2(nonClaimableVat + nonClaimVat);

            return {
                description: l.description.trim() || 'Expense / Item',
                qty,
                unitCost,
                net,
            };
        });

        const fx = currencyCode === 'NPR' ? 1 : Math.max(0, Number(exchangeRate) || 0);
        const subtotal = round2(taxable + exempt);
        const vendorBilledGrandTotal = isReverseCharge ? subtotal : round2(subtotal + vatTotal);
        const tdsCat = tdsCategoryId ? tdsList.find((t) => String(t.id) === tdsCategoryId) ?? null : null;
        const baseEligibleNpr = round2(subtotal * fx);
        const tdsApplies = tdsCat && baseEligibleNpr >= Number(tdsCat.threshold_amount || 0);
        const tdsAmount = tdsApplies ? round2((subtotal * Number(tdsCat.rate)) / 100) : 0;
        const netPayable = round2(vendorBilledGrandTotal - tdsAmount);

        return {
            lines: computedLines,
            subtotal,
            taxable,
            exempt,
            vatTotal,
            claimableVat,
            nonClaimableVat,
            vendorBilledGrandTotal,
            tdsCat,
            tdsAmount,
            netPayable,
            fx,
            baseNetPayableNpr: round2(netPayable * fx),
            bsDate: adToBs(billDate)?.formatted ?? '—',
        };
    }, [lines, taxRates, isReverseCharge, currencyCode, exchangeRate, tdsCategoryId, tdsList, billDate]);

    const postBill = async (id: number) => {
        setError(null);
        try {
            await apiRequest(`/purchase-invoices/${id}/post`, { method: 'POST' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post bill');
        }
    };

    const reverseBill = async (id: number) => {
        const reason = window.prompt('Reason for reversing purchase bill:');
        if (!reason) return;
        setError(null);
        try {
            await apiRequest(`/purchase-invoices/${id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: new Date().toISOString().slice(0, 10), reason }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reverse bill');
        }
    };

    const issueDebitNote = async (bill: PurchaseRow) => {
        const reason = window.prompt(`Debit note reason for ${bill.bill_number}:`);
        if (!reason) return;
        const amountStr = window.prompt('Debit note base amount (before VAT):', bill.taxable_amount);
        if (!amountStr) return;
        setError(null);
        try {
            await apiRequest('/debit-notes', {
                method: 'POST',
                body: JSON.stringify({
                    purchase_invoice_id: bill.id,
                    note_date: new Date().toISOString().slice(0, 10),
                    reason,
                    items: [{ description: reason, quantity: 1, unit_price: Number(amountStr) }],
                }),
            });
            setTab('debit_notes');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create debit note');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Purchase Bills, Expenses & Debit Notes"
                subtitle="Supports claimable/partial/non-claimable Input VAT, Reverse Charge VAT, and Nepal TDS on base amount."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Purchase registers"
                items={[
                    { key: 'bills', label: 'Purchase Bills', count: bills.length },
                    { key: 'debit_notes', label: 'Debit Notes', count: debitNotes.length },
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canCreate && tab === 'bills' && (
                <div className="grid grid-cols-1 lg:grid-cols-[7fr_3fr] gap-5 items-start">
                    <form onSubmit={(e) => submitBill(e, false)} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Record Purchase Bill / Expense</h2>
                        <p>Track claimable input VAT, reverse charge VAT, and TDS withholding.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                        <div className="md:col-span-5">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                Vendor / Supplier *
                            </label>
                            <select
                                required
                                value={vendorId}
                                onChange={(e) => onSelectVendor(e.target.value)}
                                className="select w-full"
                            >
                                <option value="">Select Vendor / Supplier</option>
                                {vendors.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name} ({v.currency_code})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="md:col-span-3">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                Vendor Invoice # *
                            </label>
                            <input
                                required
                                placeholder="e.g. INV-368"
                                value={vendorInvoiceNo}
                                onChange={(e) => setVendorInvoiceNo(e.target.value)}
                                className="input font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                Bill Date (BS / AD) *
                            </label>
                            <DualDateInput
                                required
                                value={billDate}
                                onChange={setBillDate}
                                ariaLabel="Purchase bill date"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                Purchase Type
                            </label>
                            <select
                                value={purchaseType}
                                onChange={(e) => {
                                    const pt = e.target.value as typeof purchaseType;
                                    setPurchaseType(pt);
                                    setIsReverseCharge(pt === 'reverse_charge_service');
                                }}
                                className="select w-full"
                            >
                                <option value="local">Local Purchase</option>
                                <option value="expense">Operating Expense</option>
                                <option value="import">Import (Customs)</option>
                                <option value="reverse_charge_service">Foreign SaaS / Reverse Charge</option>
                            </select>
                        </div>
                        <div className="md:col-span-4">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                TDS Category (Sec 88/89)
                            </label>
                            <select
                                value={tdsCategoryId}
                                onChange={(e) => setTdsCategoryId(e.target.value)}
                                className="select w-full"
                            >
                                <option value="">No TDS</option>
                                {tdsList.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.code} ({Number(t.rate)}%)
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                Currency
                            </label>
                            <input
                                value={currencyCode}
                                onChange={(e) => setCurrencyCode(e.target.value.toUpperCase())}
                                maxLength={3}
                                placeholder="NPR"
                                className="input font-mono text-center w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="block text-[11.5px] font-semibold mb-1" style={{ color: 'var(--ink-2)' }}>
                                FX Rate (NPR)
                            </label>
                            <input
                                type="number"
                                step="any"
                                min="0.0001"
                                value={exchangeRate}
                                onChange={(e) => setExchangeRate(e.target.value)}
                                disabled={currencyCode === 'NPR'}
                                placeholder="Stored rate"
                                className="input font-mono text-right w-full"
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-6 text-[13px]">
                        <label htmlFor="rc_chk" className="inline-flex items-center gap-2 cursor-pointer" style={{ color: 'var(--ink-2)' }}>
                            <input
                                type="checkbox"
                                checked={isReverseCharge}
                                onChange={(e) => setIsReverseCharge(e.target.checked)}
                                id="rc_chk"
                                className="accent-[var(--accent)] w-4 h-4"
                            />
                            <span>Self-assess 13% Reverse Charge VAT (Non-Resident Services)</span>
                        </label>
                    </div>

                    <div className="space-y-3">
                        {lines.map((line, idx) => (
                            <div
                                key={idx}
                                className="p-3 rounded-xl space-y-2.5"
                                style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}
                            >
                                <div className="grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end">
                                    <div className="md:col-span-3">
                                        <label className="block text-[11px] font-semibold mb-1 muted">Catalog Item</label>
                                        <select
                                            value={line.item_id}
                                            onChange={(e) => {
                                                const c = [...lines];
                                                c[idx].item_id = e.target.value;
                                                const found = items.find((it) => String(it.id) === e.target.value);
                                                if (found) {
                                                    c[idx].description = found.name;
                                                    c[idx].unit_price = found.default_purchase_price;
                                                    c[idx].vat_claimability = found.default_vat_claimability;
                                                    c[idx].claimable_ratio = found.default_claimable_ratio;
                                                    if (found.expense_account_id) c[idx].expense_account_id = String(found.expense_account_id);
                                                }
                                                setLines(c);
                                            }}
                                            className="select select--sm w-full"
                                        >
                                            <option value="">Custom Expense / Asset</option>
                                            {items.map((it) => (
                                                <option key={it.id} value={it.id}>
                                                    {it.sku} — {it.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="md:col-span-5">
                                        <label className="block text-[11px] font-semibold mb-1 muted">Description *</label>
                                        <input
                                            required
                                            placeholder="e.g. Domain registration or hosting"
                                            value={line.description}
                                            onChange={(e) => {
                                                const c = [...lines];
                                                c[idx].description = e.target.value;
                                                setLines(c);
                                            }}
                                            className="input input--sm w-full"
                                        />
                                    </div>
                                    <div className="md:col-span-4">
                                        <label className="block text-[11px] font-semibold mb-1 muted">Expense / Asset Account</label>
                                        <select
                                            value={line.expense_account_id}
                                            onChange={(e) => {
                                                const c = [...lines];
                                                c[idx].expense_account_id = e.target.value;
                                                setLines(c);
                                            }}
                                            className="select select--sm w-full"
                                        >
                                            <option value="">Default Expense Account</option>
                                            {accounts
                                                .filter((a) => a.sub_type !== 'header')
                                                .map((a) => (
                                                    <option key={a.id} value={a.id}>
                                                        {a.code} — {a.name}
                                                    </option>
                                                ))}
                                        </select>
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
                                            Unit Cost (Before VAT) *
                                        </label>
                                        <input
                                            required
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="e.g. 2300"
                                            value={line.unit_price}
                                            onChange={(e) => {
                                                const c = [...lines];
                                                c[idx].unit_price = e.target.value;
                                                setLines(c);
                                            }}
                                            className="input input--sm text-right font-mono w-full"
                                        />
                                    </div>
                                    <div className="md:col-span-3">
                                        <label className="block text-[11px] font-semibold mb-1 muted">VAT Claimability</label>
                                        <select
                                            value={line.vat_claimability}
                                            onChange={(e) => {
                                                const c = [...lines];
                                                const v = e.target.value as 'full' | 'partial' | 'none';
                                                c[idx].vat_claimability = v;
                                                c[idx].claimable_ratio = v === 'none' ? '0' : v === 'partial' ? '0.4' : '1';
                                                setLines(c);
                                            }}
                                            className="select select--sm w-full"
                                        >
                                            <option value="full">100% Claimable</option>
                                            <option value="partial">Partial (40%)</option>
                                            <option value="none">Non-Claimable (0%)</option>
                                        </select>
                                    </div>
                                    <div className={lines.length > 1 ? 'md:col-span-2' : 'md:col-span-3'}>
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
                                            <option value="">VAT 13%</option>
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
                        <div className="text-[12px] muted">
                            IRD Rule: For non-VAT PAN bills (e.g. rent/stationery without VAT invoice), pick <strong>VAT Exempt (0%)</strong>.
                        </div>
                        <button
                            type="button"
                            onClick={() =>
                                setLines([
                                    ...lines,
                                    {
                                        item_id: '',
                                        description: '',
                                        quantity: '1',
                                        unit_price: '',
                                        tax_rate_id: '',
                                        vat_claimability: 'full',
                                        claimable_ratio: '1',
                                        expense_account_id: '',
                                    },
                                ])
                            }
                            className="linkbtn text-[13px]"
                        >
                            + Add Line
                        </button>
                        <div className="flex gap-2">
                            <button type="submit" className="btn btn--sm">
                                Save Draft
                            </button>
                            {canPost && (
                                <button
                                    type="button"
                                    onClick={(e) => submitBill(e as unknown as React.FormEvent, true)}
                                    className="btn btn--sm btn--primary"
                                >
                                    Create & Post Bill
                                </button>
                            )}
                        </div>
                    </div>
                </form>

                    {/* 30% Live Purchase VAT Bill & TDS Breakdown Preview */}
                    <aside className="card space-y-3 text-[12.5px]">
                        <div className="border-b border-[var(--line)] pb-2.5 flex items-start justify-between gap-2">
                            <div>
                                <div className="text-[10.5px] uppercase tracking-wider muted font-semibold">
                                    {isReverseCharge ? 'REVERSE CHARGE BILL' : 'PURCHASE VAT BILL SUMMARY'}
                                </div>
                                <div className="font-bold text-[14px] leading-snug mt-0.5 truncate">
                                    {selectedVendor?.name ?? 'Select a vendor'}
                                </div>
                                <div className="muted text-[11px] font-mono">
                                    PAN: {selectedVendor?.vat_number || selectedVendor?.pan_number || '—'}
                                    {vendorInvoiceNo ? ` · Inv #${vendorInvoiceNo}` : ''}
                                </div>
                            </div>
                            <span className="pill pill--plain font-mono shrink-0">{currencyCode}</span>
                        </div>

                        <div className="flex justify-between text-[11.5px] muted font-mono border-b border-[var(--line)] pb-2">
                            <span>BS: {billPreview.bsDate}</span>
                            <span>AD: {billDate}</span>
                            {currencyCode !== 'NPR' && <span>FX: {billPreview.fx || '—'}</span>}
                        </div>

                        <div className="space-y-1.5 border-b border-[var(--line)] pb-2.5">
                            {billPreview.lines.map((l, i) => (
                                <div key={i} className="flex justify-between gap-2 text-[12px]">
                                    <div className="truncate">
                                        <span>{l.description}</span>
                                        <span className="muted font-mono ml-1 text-[11px]">
                                            ({l.qty} × {formatMoney(l.unitCost, '')})
                                        </span>
                                    </div>
                                    <span className="font-mono shrink-0">{formatMoney(l.net, '')}</span>
                                </div>
                            ))}
                        </div>

                        <div className="space-y-1.5 text-[12.5px]">
                            <div className="flex justify-between">
                                <span className="muted">Taxable Amount</span>
                                <span className="font-mono">{formatMoney(billPreview.taxable, currencyCode)}</span>
                            </div>
                            {billPreview.exempt > 0 && (
                                <div className="flex justify-between">
                                    <span className="muted">Exempt / Non-VAT</span>
                                    <span className="font-mono">{formatMoney(billPreview.exempt, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex justify-between">
                                <span className="muted">
                                    {isReverseCharge ? 'Reverse Charge VAT (13%)' : 'Input VAT (13%)'}
                                </span>
                                <span className="font-mono">{formatMoney(billPreview.vatTotal, currencyCode)}</span>
                            </div>
                            {billPreview.vatTotal > 0 && (
                                <div className="flex justify-between text-[11.5px] muted">
                                    <span>Claimable / Non-Claimable</span>
                                    <span className="font-mono">
                                        {formatMoney(billPreview.claimableVat, '')} / {formatMoney(billPreview.nonClaimableVat, '')}
                                    </span>
                                </div>
                            )}
                            <div className="flex justify-between pt-1.5 border-t border-[var(--line)] font-semibold">
                                <span>Bill Total</span>
                                <span className="font-mono">{formatMoney(billPreview.vendorBilledGrandTotal, currencyCode)}</span>
                            </div>
                            {billPreview.tdsAmount > 0 && (
                                <div className="flex justify-between text-[12px]">
                                    <span className="muted">
                                        Less: TDS ({Number(billPreview.tdsCat?.rate ?? 0)}%)
                                    </span>
                                    <span className="font-mono">-{formatMoney(billPreview.tdsAmount, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex justify-between items-baseline pt-2 border-t border-[var(--line)] text-[14px] font-bold">
                                <span>Net Payable</span>
                                <span className="font-mono">{formatMoney(billPreview.netPayable, currencyCode)}</span>
                            </div>
                            {currencyCode !== 'NPR' && (
                                <div className="flex justify-between text-[11.5px] muted">
                                    <span>NPR Equivalent</span>
                                    <span className="font-mono">
                                        {billPreview.fx ? formatMoney(billPreview.baseNetPayableNpr, 'NPR') : '—'}
                                    </span>
                                </div>
                            )}
                        </div>
                    </aside>
                </div>
            )}

            {tab === 'bills' ? (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Bill #</th>
                                    <th>Vendor / Inv #</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th className="r hide-sm">Claimable VAT</th>
                                    <th className="r hide-sm">Non-Claim VAT</th>
                                    <th className="r hide-sm">TDS</th>
                                    <th className="r">Net Payable</th>
                                    <th>Status</th>
                                    <th>Bill Scan</th>
                                    <th className="r">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {bills.length === 0 ? (
                                    <tr>
                                        <td colSpan={10} className="text-center py-8 muted">
                                            No purchase bills yet.
                                        </td>
                                    </tr>
                                ) : (
                                    bills.map((b) => (
                                        <tr key={b.id}>
                                            <td className="m-main font-mono">
                                                <button
                                                    type="button"
                                                    onClick={() => setSelectedBillId(b.id)}
                                                    className="font-semibold hover:underline text-left"
                                                >
                                                    {b.bill_number}
                                                </button>
                                            </td>
                                            <td className="m-sub">
                                                <button
                                                    type="button"
                                                    onClick={() => setSelectedBillId(b.id)}
                                                    className="hover:underline text-left"
                                                >
                                                    {b.vendor?.name}{' '}
                                                    <span className="muted font-mono">({b.vendor_invoice_number})</span>
                                                </button>
                                            </td>
                                            <td className="muted hide-sm text-xs font-mono whitespace-nowrap">
                                                <div>AD: {b.bill_date}</div>
                                                <div>BS: {b.bs_date}</div>
                                            </td>
                                            <td className="r muted hide-sm font-mono">
                                                {formatMoney(b.claimable_vat_amount, b.currency_code)}
                                            </td>
                                            <td className="r muted hide-sm font-mono">
                                                {formatMoney(b.non_claimable_vat_amount, b.currency_code)}
                                            </td>
                                            <td className="r muted hide-sm font-mono">{formatMoney(b.tds_amount, b.currency_code)}</td>
                                            <td className="r m-end bold font-mono">
                                                {formatMoney(b.net_payable_amount, b.currency_code)}
                                            </td>
                                            <td className="m-tag">
                                                <span
                                                    className={`pill ${
                                                        b.payment_status === 'paid'
                                                            ? 'pill--good'
                                                            : b.status === 'posted'
                                                              ? 'pill--info'
                                                              : 'pill--warn'
                                                    }`}
                                                >
                                                    {b.status} · {b.payment_status.replace('_', ' ')}
                                                </span>
                                            </td>
                                            <td>
                                                <AttachmentCell
                                                    entityType="purchase_invoice"
                                                    entityId={b.id}
                                                    attachments={b.attachments}
                                                    canUpload={canCreate}
                                                    onUploaded={load}
                                                />
                                            </td>
                                            <td className="r m-act space-x-1.5">
                                                {b.status === 'draft' && canPost && (
                                                    <button type="button" onClick={() => postBill(b.id)} className="btn btn--sm btn--primary">
                                                        Post
                                                    </button>
                                                )}
                                                {b.status === 'posted' && canPost && (
                                                    <button type="button" onClick={() => issueDebitNote(b)} className="btn btn--sm">
                                                        Debit Note
                                                    </button>
                                                )}
                                                {b.status === 'posted' && canReverse && Number(b.paid_amount) === 0 && Number(b.debited_amount) === 0 && (
                                                    <button type="button" onClick={() => reverseBill(b.id)} className="btn btn--sm btn--danger">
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
            ) : (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Debit Note #</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th className="hide-sm">Ref Bill</th>
                                    <th>Vendor</th>
                                    <th className="hide-sm">Reason</th>
                                    <th className="r hide-sm">Claimable VAT Adj</th>
                                    <th className="r">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {debitNotes.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="text-center py-8 muted">
                                            No debit notes yet.
                                        </td>
                                    </tr>
                                ) : (
                                    debitNotes.map((dn) => (
                                        <tr key={dn.id}>
                                            <td className="m-main font-mono">{dn.debit_note_number}</td>
                                            <td className="muted hide-sm text-xs font-mono whitespace-nowrap">
                                                <div>AD: {dn.note_date}</div>
                                                <div>BS: {dn.bs_date}</div>
                                            </td>
                                            <td className="muted font-mono hide-sm">{dn.purchase_invoice?.bill_number}</td>
                                            <td className="m-sub">{dn.vendor?.name}</td>
                                            <td className="muted hide-sm">{dn.reason}</td>
                                            <td className="r muted hide-sm font-mono">
                                                {formatMoney(dn.claimable_vat_amount, dn.currency_code)}
                                            </td>
                                            <td className="r m-end bold font-mono">{formatMoney(dn.grand_total, dn.currency_code)}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {selectedBill && (
                <>
                    <div ref={scrimRef} className="scrim" onClick={closeDrawer} />
                    <aside ref={drawerRef} className="drawer" role="dialog" aria-label="Purchase bill details">
                        <div className="px-6 py-5 border-b flex items-start justify-between gap-3" style={{ borderColor: 'var(--line)' }}>
                            <div className="min-w-0">
                                <div className="section-label">
                                    Purchase Bill · {selectedBill.purchase_type.replace(/_/g, ' ')}
                                    {selectedBill.is_reverse_charge ? ' · Reverse Charge' : ''}
                                </div>
                                <div className="flex flex-wrap items-center gap-2 mt-0.5">
                                    <h2 className="text-[22px] font-bold tracking-[-0.02em] font-mono">
                                        {selectedBill.bill_number}
                                    </h2>
                                    <span
                                        className={`pill !text-[10px] !px-2 !py-0.5 ${
                                            selectedBill.payment_status === 'paid'
                                                ? 'pill--good'
                                                : selectedBill.status === 'posted'
                                                  ? 'pill--info'
                                                  : 'pill--warn'
                                        }`}
                                    >
                                        {selectedBill.status} · {selectedBill.payment_status.replace('_', ' ')}
                                    </span>
                                </div>
                                <p className="text-xs text-[var(--muted)] mt-1">
                                    {selectedBill.vendor?.name ?? 'Vendor'} · Vendor Inv #{selectedBill.vendor_invoice_number}
                                </p>
                            </div>
                            <button type="button" onClick={closeDrawer} className="ibtn ibtn--sm shrink-0">
                                <X className="w-4 h-4" />
                            </button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-6 space-y-5">
                            <div className="drawer-item card" style={{ background: 'var(--card-2)' }}>
                                <div className="section-label">Net Payable to Vendor ({selectedBill.currency_code})</div>
                                <div className="hero-fig mt-1">
                                    {formatMoney(selectedBill.net_payable_amount, selectedBill.currency_code)}
                                </div>
                                {selectedBill.currency_code !== 'NPR' && selectedBill.base_net_payable_amount && (
                                    <div className="text-xs text-[var(--muted)] mt-1 font-mono">
                                        NPR Equivalent: {formatMoney(selectedBill.base_net_payable_amount, 'NPR')}
                                    </div>
                                )}
                                <div className="grid grid-cols-3 gap-2 mt-3 pt-3 border-t text-xs" style={{ borderColor: 'var(--line)' }}>
                                    <div>
                                        <div className="text-[var(--muted)]">Bill Total</div>
                                        <div className="font-mono font-semibold">
                                            {formatMoney(selectedBill.grand_total ?? selectedBill.net_payable_amount, selectedBill.currency_code)}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-[var(--muted)]">Paid / Debited</div>
                                        <div className="font-mono font-semibold">
                                            {formatMoney(
                                                Number(selectedBill.paid_amount) + Number(selectedBill.debited_amount),
                                                selectedBill.currency_code
                                            )}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-[var(--muted)]">Remaining Due</div>
                                        <div className="font-mono font-semibold">
                                            {formatMoney(
                                                Math.max(
                                                    0,
                                                    Number(selectedBill.net_payable_amount) -
                                                        Number(selectedBill.paid_amount) -
                                                        Number(selectedBill.debited_amount)
                                                ),
                                                selectedBill.currency_code
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div className="drawer-item divide-y text-[13px]" style={{ borderColor: 'var(--line)' }}>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">Vendor</span>
                                    <span className="font-semibold text-right">
                                        {selectedBill.vendor?.name ?? '—'}
                                        {selectedBill.vendor?.pan_number ? ` (PAN ${selectedBill.vendor.pan_number})` : ''}
                                    </span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">Vendor Invoice #</span>
                                    <span className="font-mono font-semibold">{selectedBill.vendor_invoice_number}</span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">Bill Date (AD / BS)</span>
                                    <span className="font-mono font-semibold text-right">
                                        AD: {selectedBill.bill_date} · BS: {selectedBill.bs_date}
                                    </span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">VAT Period</span>
                                    <span className="font-mono font-semibold">{selectedBill.vat_period}</span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">Taxable / Exempt</span>
                                    <span className="font-mono font-semibold text-right">
                                        {formatMoney(selectedBill.taxable_amount, selectedBill.currency_code)}
                                        {Number(selectedBill.exempt_amount ?? 0) > 0
                                            ? ` · Exempt ${formatMoney(selectedBill.exempt_amount ?? 0, selectedBill.currency_code)}`
                                            : ''}
                                    </span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">Input VAT (Claim / Non-Claim)</span>
                                    <span className="font-mono font-semibold text-right">
                                        {formatMoney(selectedBill.claimable_vat_amount, selectedBill.currency_code)} /{' '}
                                        {formatMoney(selectedBill.non_claimable_vat_amount, selectedBill.currency_code)}
                                    </span>
                                </div>
                                {selectedBill.is_reverse_charge && (
                                    <div className="py-2 flex justify-between gap-4">
                                        <span className="text-[var(--muted)]">Reverse Charge VAT (13%)</span>
                                        <span className="font-mono font-semibold">
                                            {formatMoney(selectedBill.reverse_charge_vat_amount, selectedBill.currency_code)}
                                        </span>
                                    </div>
                                )}
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">TDS Withheld</span>
                                    <span className="font-mono font-semibold text-right">
                                        {Number(selectedBill.tds_amount) > 0
                                            ? `${formatMoney(selectedBill.tds_amount, selectedBill.currency_code)}${
                                                  selectedBill.tds_category ? ` (${selectedBill.tds_category.code})` : ''
                                              }`
                                            : 'None'}
                                    </span>
                                </div>
                                <div className="py-2 flex justify-between gap-4">
                                    <span className="text-[var(--muted)]">GL Journal Entry</span>
                                    <span className="font-mono font-semibold">
                                        {selectedBill.journal_entry?.entry_number ?? 'Not posted (Draft)'}
                                    </span>
                                </div>
                                {selectedBill.notes && (
                                    <div className="py-2 flex justify-between gap-4">
                                        <span className="text-[var(--muted)]">Notes</span>
                                        <span className="text-right">{selectedBill.notes}</span>
                                    </div>
                                )}
                            </div>

                            <div className="drawer-item space-y-2.5">
                                <div className="section-label">
                                    Bill Lines ({selectedBill.items?.length ?? 0})
                                </div>
                                {(selectedBill.items ?? []).map((it) => (
                                    <div
                                        key={it.id}
                                        className="p-3.5 rounded-lg border space-y-2 text-xs"
                                        style={{ background: 'var(--card-2)', borderColor: 'var(--line)' }}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="font-semibold text-[13px]">{it.description}</div>
                                                <div className="text-[var(--muted)] mt-0.5">
                                                    {it.expense_account
                                                        ? `${it.expense_account.code} ${it.expense_account.name}`
                                                        : 'Default Account'}{' '}
                                                    · Qty {Number(it.quantity)} ×{' '}
                                                    {formatMoney(it.unit_price, selectedBill.currency_code)}
                                                </div>
                                            </div>
                                            <span
                                                className={`pill ${
                                                    it.vat_claimability === 'full'
                                                        ? 'pill--good'
                                                        : it.vat_claimability === 'partial'
                                                          ? 'pill--info'
                                                          : 'pill--warn'
                                                }`}
                                            >
                                                {it.vat_claimability === 'full'
                                                    ? '100% Claimable'
                                                    : it.vat_claimability === 'partial'
                                                      ? `Partial (${Math.round(Number(it.claimable_ratio_snapshot ?? 0) * 100)}%)`
                                                      : 'Non-Claimable'}
                                            </span>
                                        </div>
                                        <div
                                            className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t font-mono"
                                            style={{ borderColor: 'var(--line)' }}
                                        >
                                            <div>
                                                <div className="text-[10px] font-sans text-[var(--muted)]">Subtotal</div>
                                                <div>{formatMoney(it.line_subtotal, selectedBill.currency_code)}</div>
                                            </div>
                                            <div>
                                                <div className="text-[10px] font-sans text-[var(--muted)]">
                                                    VAT ({Number(it.tax_rate_snapshot ?? 0)}%)
                                                </div>
                                                <div>{formatMoney(it.tax_amount, selectedBill.currency_code)}</div>
                                            </div>
                                            <div>
                                                <div className="text-[10px] font-sans text-[var(--muted)]">Claimable VAT</div>
                                                <div>{formatMoney(it.claimable_vat_amount, selectedBill.currency_code)}</div>
                                            </div>
                                            <div>
                                                <div className="text-[10px] font-sans text-[var(--muted)]">Line Total</div>
                                                <div className="font-bold">
                                                    {formatMoney(it.line_total, selectedBill.currency_code)}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            <div className="drawer-item space-y-2">
                                <div className="section-label">Bill Scan &amp; Supporting Documents</div>
                                <AttachmentCell
                                    entityType="purchase_invoice"
                                    entityId={selectedBill.id}
                                    attachments={selectedBill.attachments}
                                    canUpload={canCreate}
                                    onUploaded={load}
                                />
                            </div>
                        </div>

                        <div
                            className="px-6 py-4 border-t flex flex-wrap items-center justify-end gap-2"
                            style={{ borderColor: 'var(--line)' }}
                        >
                            {selectedBill.status === 'draft' && canPost && (
                                <button
                                    type="button"
                                    onClick={() => postBill(selectedBill.id)}
                                    className="btn btn--sm btn--primary"
                                >
                                    Post Bill
                                </button>
                            )}
                            {selectedBill.status === 'posted' && canPost && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        issueDebitNote(selectedBill);
                                        closeDrawer();
                                    }}
                                    className="btn btn--sm"
                                >
                                    Issue Debit Note
                                </button>
                            )}
                            {selectedBill.status === 'posted' &&
                                canReverse &&
                                Number(selectedBill.paid_amount) === 0 &&
                                Number(selectedBill.debited_amount) === 0 && (
                                    <button
                                        type="button"
                                        onClick={() => reverseBill(selectedBill.id)}
                                        className="btn btn--sm btn--danger"
                                    >
                                        Reverse Bill
                                    </button>
                                )}
                            <button type="button" onClick={closeDrawer} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                    </aside>
                </>
            )}
        </div>
    );
}
