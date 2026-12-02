import React, { useEffect, useState } from 'react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, AttachmentRecord, Item, TaxRate, TdsCategory, Vendor } from '../types';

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

interface PurchaseRow {
    id: number;
    bill_number: string;
    vendor_invoice_number: string;
    bill_date: string;
    bs_date: string;
    purchase_type: string;
    is_reverse_charge: boolean;
    currency_code: string;
    taxable_amount: string;
    input_vat_total: string;
    claimable_vat_amount: string;
    non_claimable_vat_amount: string;
    reverse_charge_vat_amount: string;
    tds_amount: string;
    net_payable_amount: string;
    paid_amount: string;
    debited_amount: string;
    status: string;
    payment_status: string;
    vendor?: { id: number; name: string; pan_number?: string | null };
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
    const [tdsList, setTdsList] = useState<TdsCategory[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [bills, setBills] = useState<PurchaseRow[]>([]);
    const [debitNotes, setDebitNotes] = useState<DebitNoteRow[]>([]);
    const [error, setError] = useState<string | null>(null);

    const [vendorId, setVendorId] = useState('');
    const [vendorInvoiceNo, setVendorInvoiceNo] = useState('');
    const [billDate, setBillDate] = useState(new Date().toISOString().slice(0, 10));
    const [purchaseType, setPurchaseType] = useState<'local' | 'import' | 'expense' | 'reverse_charge_service'>('local');
    const [isReverseCharge, setIsReverseCharge] = useState(false);
    const [currencyCode, setCurrencyCode] = useState('NPR');
    const [exchangeRate, setExchangeRate] = useState('1');
    const [tdsCategoryId, setTdsCategoryId] = useState('');
    const [lines, setLines] = useState<PurchaseLineForm[]>([
        { item_id: '', description: '', quantity: '1', unit_price: '0', tax_rate_id: '', vat_claimability: 'full', claimable_ratio: '1', expense_account_id: '' },
    ]);

    const load = () => {
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: Item[] }>('/items').then((r) => setItems(r.data));
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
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
        const found = vendors.find((v) => String(v.id) === id);
        if (found) {
            setCurrencyCode(found.currency_code);
            setTdsCategoryId(found.default_tds_category_id ? String(found.default_tds_category_id) : '');
            if (found.is_non_resident) {
                setPurchaseType('reverse_charge_service');
                setIsReverseCharge(true);
                setExchangeRate(found.currency_code === 'USD' ? '135.50' : '1');
            } else {
                setPurchaseType('local');
                setIsReverseCharge(false);
                setExchangeRate('1');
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
                    exchange_rate: Number(exchangeRate),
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
            setLines([{ item_id: '', description: '', quantity: '1', unit_price: '0', tax_rate_id: '', vat_claimability: 'full', claimable_ratio: '1', expense_account_id: '' }]);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save purchase bill');
        }
    };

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
                <form onSubmit={(e) => submitBill(e, false)} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Record Purchase Bill / Expense</h2>
                        <p>Track claimable input VAT, reverse charge VAT, and TDS withholding.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-6 gap-3 items-start">
                        <select
                            required
                            value={vendorId}
                            onChange={(e) => onSelectVendor(e.target.value)}
                            className="select md:col-span-2"
                        >
                            <option value="">Select Vendor</option>
                            {vendors.map((v) => (
                                <option key={v.id} value={v.id}>
                                    {v.name} ({v.currency_code})
                                </option>
                            ))}
                        </select>
                        <input
                            required
                            placeholder="Vendor Invoice #"
                            value={vendorInvoiceNo}
                            onChange={(e) => setVendorInvoiceNo(e.target.value)}
                            className="input"
                        />
                        <DualDateInput
                            required
                            value={billDate}
                            onChange={setBillDate}
                            ariaLabel="Purchase bill date"
                        />
                        <select
                            value={purchaseType}
                            onChange={(e) => {
                                const pt = e.target.value as typeof purchaseType;
                                setPurchaseType(pt);
                                setIsReverseCharge(pt === 'reverse_charge_service');
                            }}
                            className="select"
                        >
                            <option value="local">Local Purchase</option>
                            <option value="expense">Operating Expense</option>
                            <option value="import">Import (Customs)</option>
                            <option value="reverse_charge_service">Foreign SaaS / Reverse Charge</option>
                        </select>
                        <select
                            value={tdsCategoryId}
                            onChange={(e) => setTdsCategoryId(e.target.value)}
                            className="select"
                        >
                            <option value="">No TDS</option>
                            {tdsList.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.code} ({Number(t.rate)}%)
                                </option>
                            ))}
                        </select>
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
                        <div className="flex items-center gap-2">
                            <span style={{ color: 'var(--muted)' }}>Currency / FX:</span>
                            <input
                                value={currencyCode}
                                onChange={(e) => setCurrencyCode(e.target.value.toUpperCase())}
                                maxLength={3}
                                className="input input--sm w-16 font-mono"
                            />
                            <input
                                type="number"
                                step="0.0001"
                                value={exchangeRate}
                                onChange={(e) => setExchangeRate(e.target.value)}
                                className="input input--sm w-28 font-mono"
                            />
                        </div>
                    </div>

                    <div className="space-y-2">
                        {lines.map((line, idx) => (
                            <div key={idx} className="grid grid-cols-1 md:grid-cols-7 gap-2">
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
                                    className="select select--sm"
                                >
                                    <option value="">Custom Item</option>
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
                                    className="input input--sm"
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
                                    placeholder="Unit Cost"
                                    value={line.unit_price}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].unit_price = e.target.value;
                                        setLines(c);
                                    }}
                                    className="input input--sm text-right font-mono"
                                />
                                <select
                                    value={line.expense_account_id}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].expense_account_id = e.target.value;
                                        setLines(c);
                                    }}
                                    className="select select--sm"
                                >
                                    <option value="">Expense/Asset Acc</option>
                                    {accounts
                                        .filter((a) => a.sub_type !== 'header')
                                        .map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.code} — {a.name}
                                            </option>
                                        ))}
                                </select>
                                <select
                                    value={line.vat_claimability}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        const v = e.target.value as 'full' | 'partial' | 'none';
                                        c[idx].vat_claimability = v;
                                        c[idx].claimable_ratio = v === 'none' ? '0' : v === 'partial' ? '0.4' : '1';
                                        setLines(c);
                                    }}
                                    className="select select--sm"
                                >
                                    <option value="full">100% Claimable</option>
                                    <option value="partial">Partial (40%)</option>
                                    <option value="none">Non-Claimable (0%)</option>
                                </select>
                                <select
                                    value={line.tax_rate_id}
                                    onChange={(e) => {
                                        const c = [...lines];
                                        c[idx].tax_rate_id = e.target.value;
                                        setLines(c);
                                    }}
                                    className="select select--sm"
                                >
                                    <option value="">VAT 13%</option>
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
                                        unit_price: '0',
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
                                    <th className="hide-sm">Bill Scan</th>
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
                                            <td className="m-main font-mono">{b.bill_number}</td>
                                            <td className="m-sub">
                                                {b.vendor?.name}{' '}
                                                <span className="muted font-mono">({b.vendor_invoice_number})</span>
                                            </td>
                                            <td className="muted hide-sm">
                                                {b.bill_date} ({b.bs_date})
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
                                            <td className="hide-sm">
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
                                            <td className="muted hide-sm">
                                                {dn.note_date} ({dn.bs_date})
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
        </div>
    );
}
