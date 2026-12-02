import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, Item, TaxRate } from '../types';

export function ItemsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('items.manage');
    const [items, setItems] = useState<Item[]>([]);
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [form, setForm] = useState({
        sku: '',
        name: '',
        item_type: 'service',
        unit: 'Project',
        default_sale_price: '0',
        default_purchase_price: '0',
        default_sales_tax_rate_id: '',
        default_purchase_tax_rate_id: '',
        default_vat_claimability: 'full',
        default_claimable_ratio: '1',
        revenue_account_id: '',
        expense_account_id: '',
    });

    const load = () => {
        apiRequest<{ data: Item[] }>('/items').then((r) => setItems(r.data));
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<{ data: Account[] }>('/accounts').then((r) => setAccounts(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/items', {
                method: 'POST',
                body: JSON.stringify({
                    ...form,
                    default_sales_tax_rate_id: form.default_sales_tax_rate_id ? Number(form.default_sales_tax_rate_id) : null,
                    default_purchase_tax_rate_id: form.default_purchase_tax_rate_id ? Number(form.default_purchase_tax_rate_id) : null,
                    revenue_account_id: form.revenue_account_id ? Number(form.revenue_account_id) : null,
                    expense_account_id: form.expense_account_id ? Number(form.expense_account_id) : null,
                }),
            });
            setForm({ ...form, sku: '', name: '' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create item');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Products & Services"
                subtitle="Service items, SaaS subscriptions, and expense templates with VAT claimability defaults."
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canManage && (
                <form onSubmit={handleSubmit} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Add Product / Service</h2>
                        <p>Map default sales/purchase pricing, ledger accounts, and input VAT claimability.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
                        <input
                            required
                            placeholder="SKU (e.g. SVC-QA)"
                            value={form.sku}
                            onChange={(e) => setForm({ ...form, sku: e.target.value })}
                            className="input"
                        />
                        <input
                            required
                            placeholder="Item / Service Name"
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="input md:col-span-2"
                        />
                        <input
                            required
                            placeholder="Unit (Project/Month/Hour)"
                            value={form.unit}
                            onChange={(e) => setForm({ ...form, unit: e.target.value })}
                            className="input"
                        />
                        <input
                            type="number"
                            step="0.01"
                            placeholder="Default Sale Price"
                            value={form.default_sale_price}
                            onChange={(e) => setForm({ ...form, default_sale_price: e.target.value })}
                            className="input"
                        />
                        <input
                            type="number"
                            step="0.01"
                            placeholder="Default Purchase Price"
                            value={form.default_purchase_price}
                            onChange={(e) => setForm({ ...form, default_purchase_price: e.target.value })}
                            className="input"
                        />
                        <select
                            value={form.default_vat_claimability}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    default_vat_claimability: e.target.value,
                                    default_claimable_ratio: e.target.value === 'none' ? '0' : e.target.value === 'partial' ? '0.4' : '1',
                                })
                            }
                            className="select"
                        >
                            <option value="full">Input VAT: 100% Claimable</option>
                            <option value="partial">Input VAT: Partial (e.g. 40%)</option>
                            <option value="none">Input VAT: Non-Claimable (0%)</option>
                        </select>
                        <select
                            value={form.default_sales_tax_rate_id}
                            onChange={(e) => setForm({ ...form, default_sales_tax_rate_id: e.target.value })}
                            className="select"
                        >
                            <option value="">Sales Tax Rate</option>
                            {taxRates.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.name}
                                </option>
                            ))}
                        </select>
                        <select
                            value={form.revenue_account_id}
                            onChange={(e) => setForm({ ...form, revenue_account_id: e.target.value })}
                            className="select"
                        >
                            <option value="">Revenue Account</option>
                            {accounts
                                .filter((a) => a.type === 'revenue')
                                .map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.code} — {a.name}
                                    </option>
                                ))}
                        </select>
                        <select
                            value={form.expense_account_id}
                            onChange={(e) => setForm({ ...form, expense_account_id: e.target.value })}
                            className="select"
                        >
                            <option value="">Expense / Asset Account</option>
                            {accounts
                                .filter((a) => a.type === 'expense' || a.type === 'asset')
                                .map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.code} — {a.name}
                                    </option>
                                ))}
                        </select>
                        <button type="submit" className="btn btn--primary">
                            Save Item
                        </button>
                    </div>
                </form>
            )}

            <section className="card card--flush">
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th className="hide-sm">SKU</th>
                                <th>Name</th>
                                <th className="hide-sm">Unit</th>
                                <th className="r">Sale Price</th>
                                <th className="r hide-sm">Purchase Price</th>
                                <th>Input VAT Rule</th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="text-center py-8 muted">
                                        No items configured yet.
                                    </td>
                                </tr>
                            ) : (
                                items.map((item) => (
                                    <tr key={item.id}>
                                        <td className="muted font-mono text-xs hide-sm">{item.sku}</td>
                                        <td className="m-main">
                                            <div>{item.name}</div>
                                            <div className="text-[11px] font-medium md:hidden" style={{ color: 'var(--muted)' }}>
                                                {item.sku} · {item.unit}
                                            </div>
                                        </td>
                                        <td className="muted hide-sm">{item.unit}</td>
                                        <td className="r m-end">{formatMoney(item.default_sale_price, '')}</td>
                                        <td className="r muted hide-sm">{formatMoney(item.default_purchase_price, '')}</td>
                                        <td className="m-tag">
                                            <span
                                                className={`pill ${
                                                    item.default_vat_claimability === 'full'
                                                        ? 'pill--good'
                                                        : item.default_vat_claimability === 'partial'
                                                          ? 'pill--warn'
                                                          : 'pill--plain'
                                                }`}
                                            >
                                                {item.default_vat_claimability} ({Math.round(Number(item.default_claimable_ratio) * 100)}%)
                                            </span>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    );
}
