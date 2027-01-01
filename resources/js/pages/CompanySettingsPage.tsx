import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { CompanySetting } from '../types';

export function CompanySettingsPage() {
    const { company, hasPermission, refreshSession } = useAuth();
    const canManage = hasPermission('settings.manage');
    const [form, setForm] = useState<CompanySetting | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [daysText, setDaysText] = useState('15, 20');

    useEffect(() => {
        apiRequest<{ data: CompanySetting }>('/company-settings').then((res) => {
            setForm(res.data);
            const days = res.data.ird_reminder_bs_days;
            if (Array.isArray(days) && days.length > 0) {
                setDaysText(days.join(', '));
            }
        });
    }, []);

    if (!form) {
        return (
            <div className="space-y-6">
                <PageHeader
                    title="Company Settings"
                    subtitle={`Details, document numbering and reminders of ${company?.company_name}.`}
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
            const parsedDays = daysText
                .split(/[\s,;]+/)
                .map((d) => Number(d.trim()))
                .filter((n) => Number.isInteger(n) && n >= 1 && n <= 25);

            const res = await apiRequest<{ data: CompanySetting }>('/company-settings', {
                method: 'PUT',
                body: JSON.stringify({
                    ...form,
                    ird_reminder_bs_days: parsedDays.length > 0 ? Array.from(new Set(parsedDays)) : [15, 20],
                }),
            });
            setForm(res.data);
            setMessage('Company settings saved and logged in audit trail.');
            refreshSession().catch(() => {});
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
                subtitle={`Details, document numbering and reminders of ${company?.company_name}.`}
            />

            {message && <div className="alert alert--good">{message}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            <form onSubmit={handleSubmit} className="card space-y-6">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label className="field-label">Company Display Name *</label>
                        <input
                            placeholder="e.g. Himal Traders"
                            value={form.company_name}
                            disabled={!canManage}
                            onChange={(e) => setField('company_name', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">Legal Registered Name *</label>
                        <input
                            placeholder="e.g. Himal Traders Pvt. Ltd."
                            value={form.legal_name}
                            disabled={!canManage}
                            onChange={(e) => setField('legal_name', e.target.value)}
                            className="input w-full"
                        />
                    </div>
                    <div>
                        <label className="field-label">PAN Number (9 digits)</label>
                        <input
                            placeholder="9 digits"
                            value={form.pan_number ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('pan_number', e.target.value)}
                            className="input w-full font-mono"
                        />
                    </div>
                    <div>
                        <label className="field-label">VAT Number (9 digits)</label>
                        <input
                            placeholder="9 digits"
                            value={form.vat_number ?? ''}
                            disabled={!canManage}
                            onChange={(e) => setField('vat_number', e.target.value)}
                            className="input w-full font-mono"
                        />
                    </div>
                    <div>
                        <label className="field-label">IRD Office Name</label>
                        <input
                            placeholder="e.g. Inland Revenue Office, Lalitpur"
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
                            placeholder="e.g. Jhamsikhel-3, Lalitpur"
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
                                placeholder="e.g. Lalitpur"
                                value={form.city}
                                disabled={!canManage}
                                onChange={(e) => setField('city', e.target.value)}
                                className="input w-full"
                            />
                            <input
                                placeholder="e.g. Bagmati"
                                value={form.province}
                                disabled={!canManage}
                                onChange={(e) => setField('province', e.target.value)}
                                className="input w-full"
                            />
                        </div>
                    </div>
                    {(
                        [
                            ['address_line_2', 'Address Line 2', 'e.g. Ward, building or floor', 'text'],
                            ['country', 'Country *', 'e.g. Nepal', 'text'],
                            ['phone', 'Phone (printed on invoices)', 'e.g. +977 1 5XXXXXX', 'text'],
                            ['email', 'Email (printed on invoices, receives replies)', 'e.g. accounts@company.com', 'email'],
                            ['website', 'Website', 'e.g. www.company.com', 'text'],
                            ['registration_number', 'Company Registration Number', 'e.g. as on the certificate', 'text'],
                        ] as const
                    ).map(([key, label, placeholder, type]) => (
                        <div key={key}>
                            <label className="field-label" htmlFor={`company-${key}`}>
                                {label}
                            </label>
                            <input
                                id={`company-${key}`}
                                type={type}
                                placeholder={placeholder}
                                value={form[key] ?? ''}
                                disabled={!canManage}
                                onChange={(e) => setField(key, e.target.value)}
                                className="input w-full"
                            />
                        </div>
                    ))}
                </div>

                <div>
                    <div className="chead mb-3">
                        <h2>Document Numbering Prefixes</h2>
                        <p>Sequential prefixes stamped across quotations, invoices, bills, and journals.</p>
                    </div>
                    <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                        {(
                            [
                                ['quotation_prefix', 'Quotation', 'QTN'],
                                ['sales_invoice_prefix', 'Sales Invoice', 'INV'],
                                ['purchase_invoice_prefix', 'Purchase Bill', 'BILL'],
                                ['credit_note_prefix', 'Credit Note', 'CN'],
                                ['debit_note_prefix', 'Debit Note', 'DN'],
                                ['payment_prefix', 'Payment', 'PAY'],
                                ['journal_entry_prefix', 'Journal Entry', 'JE'],
                            ] as const
                        ).map(([key, label, ph]) => (
                            <div key={key}>
                                <label className="field-label">{label}</label>
                                <input
                                    placeholder={ph}
                                    value={form[key]}
                                    disabled={!canManage}
                                    onChange={(e) => setField(key, e.target.value)}
                                    className="input input--sm w-full font-mono"
                                />
                            </div>
                        ))}
                    </div>
                </div>

                <div>
                    <div className="chead mb-3">
                        <h2>IRD Filing Email Reminders (15th &amp; 20th BS)</h2>
                        <p>
                            Automatically notify Admin, Accountant users, and custom emails before the 25th BS statutory VAT &amp; e-TDS deadline.
                        </p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div className="space-y-3">
                            <label className="inline-flex items-center gap-2 text-sm font-medium">
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={form.ird_reminders_enabled ?? true}
                                    onChange={(e) =>
                                        setForm((prev) =>
                                            prev ? { ...prev, ird_reminders_enabled: e.target.checked } : prev
                                        )
                                    }
                                />
                                Enable Automatic Daily BS Filing Reminders
                            </label>
                            <label className="inline-flex items-center gap-2 text-sm font-medium block">
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={form.ird_reminder_notify_roles ?? true}
                                    onChange={(e) =>
                                        setForm((prev) =>
                                            prev ? { ...prev, ird_reminder_notify_roles: e.target.checked } : prev
                                        )
                                    }
                                />
                                Send to All Active Admin &amp; Accountant Users
                            </label>
                            <div>
                                <label className="field-label">Reminder BS Days of Due Month (e.g. 15, 20)</label>
                                <input
                                    value={daysText}
                                    disabled={!canManage}
                                    onChange={(e) => setDaysText(e.target.value)}
                                    placeholder="15, 20"
                                    className="input input--sm w-full font-mono"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="field-label">Additional Email Recipients (comma or newline separated)</label>
                            <textarea
                                rows={4}
                                disabled={!canManage}
                                value={form.ird_reminder_emails ?? ''}
                                onChange={(e) => setField('ird_reminder_emails', e.target.value)}
                                placeholder="ca@firm.com.np, director@company.com"
                                className="textarea w-full text-sm"
                            />
                        </div>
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
