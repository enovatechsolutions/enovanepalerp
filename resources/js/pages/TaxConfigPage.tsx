import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { TaxRate, TdsCategory } from '../types';

export function TaxConfigPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('taxes.manage');
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [tdsList, setTdsList] = useState<TdsCategory[]>([]);
    const [error, setError] = useState<string | null>(null);

    const [newTax, setNewTax] = useState({
        code: '',
        name: '',
        tax_type: 'vat_standard',
        rate: '13',
        effective_from: new Date().toISOString().slice(0, 10),
    });

    const [newTds, setNewTds] = useState({
        code: '',
        name: '',
        section_ref: 'Sec 88(1)',
        rate: '1.5',
        threshold_amount: '0',
        applies_to: 'vendor',
        effective_from: new Date().toISOString().slice(0, 10),
    });

    const load = () => {
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<{ data: TdsCategory[] }>('/tds-categories').then((r) => setTdsList(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const addTaxRate = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/tax-rates', { method: 'POST', body: JSON.stringify(newTax) });
            setNewTax({ ...newTax, code: '', name: '' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create tax rate');
        }
    };

    const addTds = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/tds-categories', { method: 'POST', body: JSON.stringify(newTds) });
            setNewTds({ ...newTds, code: '', name: '' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create TDS category');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Nepal VAT & TDS Rate Configuration"
                subtitle="Configured by effective date and fiscal year; finalized transactions snapshot these rates permanently."
            />

            {error && <div className="alert alert--bad">{error}</div>}

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>VAT Rates</h2>
                        <p>Standard 13%, 0% export zero-rated, and VAT exempt classifications.</p>
                    </div>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Name</th>
                                <th>Type</th>
                                <th className="r">Rate (%)</th>
                                <th className="hide-sm">Effective From</th>
                                <th className="hide-sm">FY</th>
                            </tr>
                        </thead>
                        <tbody>
                            {taxRates.map((t) => (
                                <tr key={t.id}>
                                    <td className="font-mono text-xs">{t.code}</td>
                                    <td className="m-main">{t.name}</td>
                                    <td className="m-tag">
                                        <span className="pill pill--plain">{t.tax_type}</span>
                                    </td>
                                    <td className="r m-end bold font-mono">{Number(t.rate).toFixed(2)}%</td>
                                    <td className="muted m-sub">{t.effective_from}</td>
                                    <td className="muted hide-sm">{t.fiscal_year?.code ?? 'All'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {canManage && (
                    <form onSubmit={addTaxRate} className="card__well grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end">
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Tax Code *</label>
                            <input
                                required
                                placeholder="e.g. VAT-13"
                                value={newTax.code}
                                onChange={(e) => setNewTax({ ...newTax, code: e.target.value })}
                                className="input input--sm font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label--sub">Tax Name *</label>
                            <input
                                required
                                placeholder="e.g. Standard Nepal VAT 13%"
                                value={newTax.name}
                                onChange={(e) => setNewTax({ ...newTax, name: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Tax Type</label>
                            <select
                                value={newTax.tax_type}
                                onChange={(e) => setNewTax({ ...newTax, tax_type: e.target.value })}
                                className="select select--sm w-full"
                            >
                                <option value="vat_standard">Standard VAT</option>
                                <option value="vat_zero">Zero-Rated (0%)</option>
                                <option value="vat_exempt">Exempt</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Rate (%) *</label>
                            <input
                                required
                                type="number"
                                step="0.01"
                                min="0"
                                placeholder="13.00"
                                value={newTax.rate}
                                onChange={(e) => setNewTax({ ...newTax, rate: e.target.value })}
                                className="input input--sm font-mono text-right w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <button type="submit" className="btn btn--sm btn--primary w-full">
                                Add VAT Rate
                            </button>
                        </div>
                    </form>
                )}
            </section>

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>TDS Categories (Income Tax Act, 2058)</h2>
                        <p>Withholding tax sections, applicability, and thresholds.</p>
                    </div>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Category</th>
                                <th className="hide-sm">Section</th>
                                <th>Applies To</th>
                                <th className="r">Rate (%)</th>
                                <th className="r hide-sm">Threshold (NPR)</th>
                            </tr>
                        </thead>
                        <tbody>
                            {tdsList.map((tds) => (
                                <tr key={tds.id}>
                                    <td className="font-mono text-xs">{tds.code}</td>
                                    <td className="m-main">{tds.name}</td>
                                    <td className="muted m-sub">{tds.section_ref}</td>
                                    <td className="m-tag">
                                        <span className="pill pill--plain capitalize">{tds.applies_to}</span>
                                    </td>
                                    <td className="r m-end bold font-mono">{Number(tds.rate).toFixed(2)}%</td>
                                    <td className="r muted hide-sm font-mono">
                                        {Number(tds.threshold_amount).toLocaleString()}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {canManage && (
                    <form onSubmit={addTds} className="card__well grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end">
                        <div className="md:col-span-2">
                            <label className="field-label--sub">TDS Code *</label>
                            <input
                                required
                                placeholder="e.g. TDS-1.5"
                                value={newTds.code}
                                onChange={(e) => setNewTds({ ...newTds, code: e.target.value })}
                                className="input input--sm font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-3">
                            <label className="field-label--sub">Category Name *</label>
                            <input
                                required
                                placeholder="e.g. VAT Service Fee"
                                value={newTds.name}
                                onChange={(e) => setNewTds({ ...newTds, name: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Act Section *</label>
                            <input
                                required
                                placeholder="e.g. Sec 88(1)"
                                value={newTds.section_ref}
                                onChange={(e) => setNewTds({ ...newTds, section_ref: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Applies To</label>
                            <select
                                value={newTds.applies_to}
                                onChange={(e) => setNewTds({ ...newTds, applies_to: e.target.value })}
                                className="select select--sm w-full"
                            >
                                <option value="vendor">Vendor</option>
                                <option value="client">Client</option>
                                <option value="both">Both</option>
                            </select>
                        </div>
                        <div className="md:col-span-1">
                            <label className="field-label--sub">Rate % *</label>
                            <input
                                required
                                type="number"
                                step="0.01"
                                min="0"
                                placeholder="1.5"
                                value={newTds.rate}
                                onChange={(e) => setNewTds({ ...newTds, rate: e.target.value })}
                                className="input input--sm font-mono text-right w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <button type="submit" className="btn btn--sm btn--primary w-full">
                                Add TDS
                            </button>
                        </div>
                    </form>
                )}
            </section>
        </div>
    );
}
