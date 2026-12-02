import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { CompanySetting } from '../types';

export function CompanySettingsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('settings.manage');
    const [form, setForm] = useState<CompanySetting | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        apiRequest<{ data: CompanySetting }>('/company-settings').then((res) => setForm(res.data));
    }, []);

    if (!form) {
        return (
            <div className="space-y-6">
                <PageHeader
                    title="Company Settings"
                    subtitle="Central configuration for Enova Tech Solution (single-company phase)."
                />
                <div className="card text-sm" style={{ color: 'var(--muted)' }}>
                    Loading company settings…
                </div>
            </div>
        );
    }

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);
        setMessage(null);
        setError(null);
        try {
            const res = await apiRequest<{ data: CompanySetting }>('/company-settings', {
                method: 'PUT',
                body: JSON.stringify(form),
            });
            setForm(res.data);
            setMessage('Company settings saved and logged in audit trail.');
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update settings');
        } finally {
            setSaving(false);
        }
    };

    const setField = (key: keyof CompanySetting, value: string) =>
        setForm((prev) => (prev ? { ...prev, [key]: value } : prev));

    return (
        <div className="max-w-4xl space-y-6">
            <PageHeader
                title="Company Settings"
                subtitle="Central configuration for Enova Tech Solution (single-company phase)."
            />

            {message && <div className="alert alert--good">{message}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            <form onSubmit={handleSubmit} className="card space-y-6">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label className="field-label">Company Display Name</label>
                        <input
                            value={form.company_name}
                            disabled={!canManage}
                            onChange={(e) => setField('company_name', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">Legal Registered Name</label>
                        <input
                            value={form.legal_name}
                            disabled={!canManage}
                            onChange={(e) => setField('legal_name', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">PAN Number (9 digits)</label>
                        <input
                            value={form.pan_number ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('pan_number', e.target.value)}
                            className="input w-full font-mono"
                        />
                    </div>
                    <div>
                        <label className="field-label">VAT Number (9 digits)</label>
                        <input
                            value={form.vat_number ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('vat_number', e.target.value)}
                            className="input w-full font-mono"
                        />
                    </div>
                    <div>
                        <label className="field-label">IRD Office Name</label>
                        <input
                            value={form.ird_office_name ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('ird_office_name', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">VAT Filing Frequency</label>
                        <select
                            value={form.vat_filing_frequency}
                            disabled={!canManage}
                            onChange={(e) => setField('vat_filing_frequency', e.target.value)}
                            className="select w-full"
                        >
                            <option value="monthly">Monthly (BS Month)</option>
                            <option value="trimester">Four-Monthly (Chaumasik)</option>
                        </select>
                    </div>
                    <div>
                        <label className="field-label">Address Line 1</label>
                        <input
                            value={form.address_line_1 ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('address_line_1', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">City / Province</label>
                        <div className="grid grid-cols-2 gap-2">
                            <input
                                value={form.city}
                                disabled={!canManage}
                                onChange={(e) => setField('city', e.target.value)}
                                className="input w-full"
                            />
                            <input
                                value={form.province}
                                disabled={!canManage}
                                onChange={(e) => setField('province', e.target.value)}
                                className="input w-full"
                            />
                        </div>
                    </div>
                </div>

                <div>
                    <div className="chead mb-3">
                        <h2>Document Numbering Prefixes</h2>
                        <p>Sequential prefixes stamped across quotations, invoices, bills, and journals.</p>
                    </div>
                    <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                        {(
                            [
                                ['quotation_prefix', 'Quotation'],
                                ['sales_invoice_prefix', 'Sales Invoice'],
                                ['purchase_invoice_prefix', 'Purchase Bill'],
                                ['credit_note_prefix', 'Credit Note'],
                                ['debit_note_prefix', 'Debit Note'],
                                ['payment_prefix', 'Payment'],
                                ['journal_entry_prefix', 'Journal Entry'],
                            ] as const
                        ).map(([key, label]) => (
                            <div key={key}>
                                <label className="field-label">{label}</label>
                                <input
                                    value={form[key]}
                                    disabled={!canManage}
                                    onChange={(e) => setField(key, e.target.value)}
                                    className="input input--sm w-full font-mono"
                                />
                            </div>
                        ))}
                    </div>
                </div>

                {canManage && (
                    <div className="flex justify-end">
                        <button type="submit" disabled={saving} className="btn btn--primary">
                            {saving ? 'Saving…' : 'Save Company Settings'}
                        </button>
                    </div>
                )}
            </form>
        </div>
    );
}
