import React, { useEffect, useState } from 'react';
import { apiRequest, ApiError } from '../lib/api';
import { CloudSettings } from '../types';
import { PrivateFile } from './PrivateFile';

const FIELDS = [
    { key: 'operator_name', label: 'Your Company Name *', type: 'text', required: true, hint: 'Named in the terms and the privacy policy.' },
    { key: 'contact_email', label: 'Contact Email *', type: 'email', required: true, hint: 'Customers write to this address.' },
    { key: 'monthly_price', label: 'Price for 1 Month (NPR)', type: 'number', required: false, hint: 'Leave it empty to offer no monthly plan.' },
    { key: 'yearly_price', label: 'Price for 1 Year (NPR)', type: 'number', required: false, hint: 'Leave it empty to offer no yearly plan.' },
    { key: 'bank_name', label: 'Bank', type: 'text', required: false, hint: null },
    { key: 'bank_branch', label: 'Branch', type: 'text', required: false, hint: null },
    { key: 'account_name', label: 'Account Name', type: 'text', required: false, hint: null },
    { key: 'account_number', label: 'Account Number', type: 'text', required: false, hint: null },
] as const;

export function OperatorSettings() {
    const [settings, setSettings] = useState<CloudSettings | null>(null);
    const [qr, setQr] = useState<File | null>(null);
    const [removeQr, setRemoveQr] = useState(false);
    // A new number makes React read the saved picture again and empty the file field.
    const [savedCount, setSavedCount] = useState(0);
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        apiRequest<{ data: CloudSettings }>('/operator/settings')
            .then((res) => setSettings(res.data))
            .catch((err) => setError(err instanceof ApiError ? err.message : 'The payment details could not be loaded.'));
    }, []);

    if (!settings) {
        return (
            <div role="status" className={error ? 'alert alert--bad' : 'card text-sm'}>
                {error ?? 'Loading…'}
            </div>
        );
    }

    // A browser can fill in several fields at once, before this form is drawn again.
    const setField = (key: (typeof FIELDS)[number]['key'], value: string) =>
        setSettings((current) => current && { ...current, [key]: value });

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setMessage(null);
        setError(null);
        setSaving(true);
        const form = new FormData();
        FIELDS.forEach((field) => form.append(field.key, settings[field.key] ?? ''));
        if (qr) form.append('qr', qr);
        if (removeQr) form.append('remove_qr', '1');
        try {
            const res = await apiRequest<{ data: CloudSettings }>('/operator/settings', { method: 'POST', body: form });
            setSettings(res.data);
            setQr(null);
            setRemoveQr(false);
            setSavedCount((count) => count + 1);
            setMessage('Saved. Every company sees these details under Billing.');
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The details could not be saved. Try again.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={handleSubmit} className="card space-y-5">
            <div className="chead mb-0">
                <h2>Payment Details</h2>
                <p>Companies see these when they pay. A new price counts for the slips that are sent after it.</p>
            </div>
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {FIELDS.map((field) => (
                    <div key={field.key}>
                        <label className="field-label" htmlFor={`cloud-${field.key}`}>
                            {field.label}
                        </label>
                        <input
                            id={`cloud-${field.key}`}
                            type={field.type}
                            required={field.required}
                            min={field.type === 'number' ? 1 : undefined}
                            step={field.type === 'number' ? '0.01' : undefined}
                            value={settings[field.key] ?? ''}
                            onChange={(e) => setField(field.key, e.target.value)}
                            className="input w-full"
                        />
                        {field.hint && (
                            <p className="text-xs mt-1" style={{ color: 'var(--muted)' }}>
                                {field.hint}
                            </p>
                        )}
                    </div>
                ))}
            </div>
            <div key={savedCount} className="space-y-3">
                <label className="field-label" htmlFor="cloud-qr">
                    QR Code (JPG, PNG or WebP, up to 2 MB)
                </label>
                {settings.has_qr && !removeQr && (
                    <PrivateFile path="/operator/settings/qr" title="Your QR code" className="w-56 bg-white p-2" />
                )}
                <input
                    id="cloud-qr"
                    type="file"
                    accept=".jpg,.jpeg,.png,.webp"
                    onChange={(e) => setQr(e.target.files?.[0] ?? null)}
                    className="input text-xs w-full pt-2"
                />
                {settings.has_qr && !qr && (
                    <label className="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" checked={removeQr} onChange={(e) => setRemoveQr(e.target.checked)} />
                        Remove the QR code
                    </label>
                )}
            </div>
            {message && (
                <div role="status" className="alert alert--good">
                    {message}
                </div>
            )}
            {error && (
                <div role="alert" className="alert alert--bad">
                    {error}
                </div>
            )}
            <button type="submit" disabled={saving} className="btn btn--primary">
                {saving ? 'Saving…' : 'Save'}
            </button>
        </form>
    );
}
