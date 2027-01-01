import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { TdsCategory, Vendor } from '../types';

export function VendorsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('vendors.manage');
    const [vendors, setVendors] = useState<Vendor[]>([]);
    const [tdsList, setTdsList] = useState<TdsCategory[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [form, setForm] = useState({
        name: '',
        vendor_type: 'local_vat',
        is_vat_registered: true,
        is_non_resident: false,
        pan_number: '',
        default_tds_category_id: '',
        country: 'Nepal',
        currency_code: 'NPR',
    });

    const load = () => {
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: TdsCategory[] }>('/tds-categories').then((r) => setTdsList(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/vendors', {
                method: 'POST',
                body: JSON.stringify({
                    ...form,
                    pan_number: form.pan_number || null,
                    vat_number: form.is_vat_registered && form.pan_number ? form.pan_number : null,
                    default_tds_category_id: form.default_tds_category_id ? Number(form.default_tds_category_id) : null,
                }),
            });
            setForm({
                name: '',
                vendor_type: 'local_vat',
                is_vat_registered: true,
                is_non_resident: false,
                pan_number: '',
                default_tds_category_id: '',
                country: 'Nepal',
                currency_code: 'NPR',
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create vendor');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Vendors & Suppliers"
                subtitle="VAT-registered suppliers, PAN-only contractors, landlords, and non-resident SaaS/cloud providers."
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canManage && (
                <form onSubmit={handleSubmit} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>New Vendor</h2>
                        <p>Set VAT registration and default Income Tax Act 2058 TDS withholding rules.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <div className="md:col-span-4">
                            <label className="field-label">Vendor / Supplier Name *</label>
                            <input
                                required
                                placeholder="e.g. Example Supplier Pvt. Ltd."
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label">Vendor Classification *</label>
                            <select
                                value={form.vendor_type}
                                onChange={(e) => {
                                    const vt = e.target.value;
                                    setForm({
                                        ...form,
                                        vendor_type: vt,
                                        is_vat_registered: vt === 'local_vat',
                                        is_non_resident: vt === 'non_resident',
                                        currency_code: vt === 'non_resident' ? 'USD' : 'NPR',
                                        country: vt === 'non_resident' ? 'United States' : 'Nepal',
                                    });
                                }}
                                className="select w-full"
                            >
                                <option value="local_vat">Local VAT Registered (1.5% TDS)</option>
                                <option value="local_pan">Local PAN Only (15% TDS)</option>
                                <option value="non_resident">Non-Resident Cloud/SaaS (Reverse Charge + 15% TDS)</option>
                                <option value="government">Government / Utility</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">PAN (9 digits)</label>
                            <input
                                placeholder="e.g. 601234567"
                                value={form.pan_number}
                                onChange={(e) => setForm({ ...form, pan_number: e.target.value })}
                                className="input font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">Currency</label>
                            <select
                                value={form.currency_code}
                                onChange={(e) => setForm({ ...form, currency_code: e.target.value })}
                                className="select w-full"
                            >
                                <option value="NPR">NPR</option>
                                <option value="USD">USD</option>
                                <option value="EUR">EUR</option>
                                <option value="INR">INR</option>
                            </select>
                        </div>
                        <div className="md:col-span-5">
                            <label className="field-label">Default TDS Category (Optional)</label>
                            <select
                                value={form.default_tds_category_id}
                                onChange={(e) => setForm({ ...form, default_tds_category_id: e.target.value })}
                                className="select w-full"
                            >
                                <option value="">None / Select at Bill Time</option>
                                {tdsList.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.name} ({Number(t.rate)}%)
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="md:col-span-5">
                            <label className="field-label">Country</label>
                            <input
                                placeholder="e.g. Nepal"
                                value={form.country}
                                onChange={(e) => setForm({ ...form, country: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <button type="submit" className="btn btn--primary w-full">
                                Add Vendor
                            </button>
                        </div>
                    </div>
                </form>
            )}

            <section className="card card--flush">
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th className="hide-sm">Code</th>
                                <th>Name</th>
                                <th>Classification</th>
                                <th className="hide-sm">PAN</th>
                                <th className="hide-sm">Default TDS</th>
                                <th className="r">Currency</th>
                            </tr>
                        </thead>
                        <tbody>
                            {vendors.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="text-center py-8 muted">
                                        No vendors yet.
                                    </td>
                                </tr>
                            ) : (
                                vendors.map((v) => (
                                    <tr key={v.id}>
                                        <td className="muted font-mono text-xs hide-sm">{v.code}</td>
                                        <td className="m-main">{v.name}</td>
                                        <td className="m-tag">
                                            <span
                                                className={`pill ${
                                                    v.is_non_resident
                                                        ? 'pill--warn'
                                                        : v.is_vat_registered
                                                          ? 'pill--good'
                                                          : 'pill--plain'
                                                }`}
                                            >
                                                {v.vendor_type.replace('_', ' ')} ·{' '}
                                                {v.is_non_resident ? 'Non-Resident' : v.is_vat_registered ? 'VAT' : 'Non-VAT'}
                                            </span>
                                        </td>
                                        <td className="muted font-mono text-xs hide-sm">{v.pan_number ?? '—'}</td>
                                        <td className="muted m-sub">
                                            {v.default_tds_category
                                                ? `${v.default_tds_category.code} (${Number(v.default_tds_category.rate)}%)`
                                                : '—'}
                                        </td>
                                        <td className="r m-end font-mono">{v.currency_code}</td>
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
