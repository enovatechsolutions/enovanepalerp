import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { Client } from '../types';

export function ClientsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('clients.manage');
    const [clients, setClients] = useState<Client[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [form, setForm] = useState({
        name: '',
        client_type: 'domestic_b2b',
        pan_number: '',
        email: '',
        phone: '',
        city: '',
        country: 'Nepal',
        currency_code: 'NPR',
        payment_terms_days: '15',
    });

    const load = () => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/clients', {
                method: 'POST',
                body: JSON.stringify({
                    ...form,
                    pan_number: form.pan_number || null,
                    vat_number: form.pan_number || null,
                    payment_terms_days: Number(form.payment_terms_days),
                }),
            });
            setForm({
                name: '',
                client_type: 'domestic_b2b',
                pan_number: '',
                email: '',
                phone: '',
                city: '',
                country: 'Nepal',
                currency_code: 'NPR',
                payment_terms_days: '15',
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create client');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Clients"
                subtitle="Domestic B2B/B2C and foreign export software clients."
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canManage && (
                <form onSubmit={handleSubmit} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>New Client</h2>
                        <p>Register domestic VAT/PAN customers or zero-rated foreign export accounts.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <div className="md:col-span-4">
                            <label className="field-label">Client / Company Name *</label>
                            <input
                                required
                                placeholder="e.g. Himalayan Web Pvt. Ltd."
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label">Client Classification *</label>
                            <select
                                value={form.client_type}
                                onChange={(e) => {
                                    const ct = e.target.value;
                                    setForm({
                                        ...form,
                                        client_type: ct,
                                        currency_code: ct === 'foreign_export' ? 'USD' : 'NPR',
                                        country: ct === 'foreign_export' ? 'United States' : 'Nepal',
                                    });
                                }}
                                className="select w-full"
                            >
                                <option value="domestic_b2b">Domestic B2B (VAT/PAN)</option>
                                <option value="domestic_b2c">Domestic B2C</option>
                                <option value="foreign_export">Foreign Export (0% VAT)</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">PAN / VAT (9 digits)</label>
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
                                <option value="GBP">GBP</option>
                                <option value="AUD">AUD</option>
                            </select>
                        </div>
                        <div className="md:col-span-3">
                            <label className="field-label">Billing Email</label>
                            <input
                                type="email"
                                placeholder="e.g. accounts@client.com"
                                value={form.email}
                                onChange={(e) => setForm({ ...form, email: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-3">
                            <label className="field-label">Phone Number</label>
                            <input
                                placeholder="e.g. +977 9800000000"
                                value={form.phone}
                                onChange={(e) => setForm({ ...form, phone: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label" htmlFor="client-city">
                                City
                            </label>
                            <input
                                id="client-city"
                                placeholder="e.g. Kathmandu"
                                value={form.city}
                                onChange={(e) => setForm({ ...form, city: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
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
                                Add Client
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
                                <th>Type</th>
                                <th className="hide-sm">PAN</th>
                                <th className="r">Currency</th>
                                <th className="hide-sm">Country</th>
                            </tr>
                        </thead>
                        <tbody>
                            {clients.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="text-center py-8 muted">
                                        No clients yet.
                                    </td>
                                </tr>
                            ) : (
                                clients.map((c) => (
                                    <tr key={c.id}>
                                        <td className="muted font-mono text-xs hide-sm">{c.code}</td>
                                        <td className="m-main">{c.name}</td>
                                        <td className="m-tag">
                                            <span
                                                className={`pill ${
                                                    c.client_type === 'foreign_export'
                                                        ? 'pill--info'
                                                        : c.client_type === 'domestic_b2b'
                                                          ? 'pill--accent'
                                                          : 'pill--plain'
                                                }`}
                                            >
                                                {c.client_type.replace('_', ' ')}
                                            </span>
                                        </td>
                                        <td className="muted font-mono text-xs hide-sm">{c.pan_number ?? '—'}</td>
                                        <td className="r m-end font-mono">{c.currency_code}</td>
                                        <td className="muted m-sub">{c.country}</td>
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
