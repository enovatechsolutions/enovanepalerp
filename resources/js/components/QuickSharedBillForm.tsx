import React, { useState } from 'react';
import { Check, Copy, Upload } from 'lucide-react';
import { DualDateInput } from './DualDateInput';
import { apiRequest, ApiError } from '../lib/api';
import { Client } from '../types';

interface QuickSharedBillFormProps {
    clients: Client[];
    onCreated: () => void;
}

export function QuickSharedBillForm({ clients, onCreated }: QuickSharedBillFormProps) {
    const [clientId, setClientId] = useState('');
    const [recipientName, setRecipientName] = useState('');
    const [recipientEmail, setRecipientEmail] = useState('');
    const [title, setTitle] = useState('');
    const [referenceNo, setReferenceNo] = useState('');
    const [billDate, setBillDate] = useState(new Date().toISOString().slice(0, 10));
    const [amountNpr, setAmountNpr] = useState('');
    const [notes, setNotes] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [shareImmediately, setShareImmediately] = useState(true);
    const [expiresDays, setExpiresDays] = useState('15');
    const [requireOtp, setRequireOtp] = useState(false);
    const [sendEmail, setSendEmail] = useState(false);

    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [createdBundle, setCreatedBundle] = useState<{
        title: string;
        shareUrl: string;
        plainPassword: string | null;
        requireOtp: boolean;
    } | null>(null);
    const [copied, setCopied] = useState(false);

    const onSelectClient = (id: string) => {
        setClientId(id);
        const found = clients.find((c) => String(c.id) === id);
        if (found) {
            setRecipientName(found.name);
            setRecipientEmail(found.email || '');
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!file) {
            setError('Please select a PDF or image bill file to upload.');
            return;
        }
        setBusy(true);
        setError(null);
        setCreatedBundle(null);

        const fd = new FormData();
        fd.append('title', title);
        if (referenceNo.trim()) fd.append('reference_no', referenceNo.trim());
        if (billDate) fd.append('bill_date', billDate);
        if (clientId) fd.append('client_id', clientId);
        if (recipientName.trim()) fd.append('recipient_name', recipientName.trim());
        if (recipientEmail.trim()) fd.append('recipient_email', recipientEmail.trim());
        if (amountNpr.trim()) fd.append('amount_npr', amountNpr.trim());
        if (notes.trim()) fd.append('notes', notes.trim());
        fd.append('file', file);
        fd.append('share_immediately', shareImmediately ? '1' : '0');
        fd.append('expires_in_days', expiresDays || '15');
        fd.append('require_email_otp', requireOtp ? '1' : '0');
        fd.append('send_email', sendEmail ? '1' : '0');

        try {
            const res = await apiRequest<{
                data: {
                    shared_bill: { title: string };
                    plain_password: string | null;
                    share_url: string | null;
                };
            }>('/shared-bills', {
                method: 'POST',
                body: fd,
            });

            if (res.data.share_url) {
                setCreatedBundle({
                    title: res.data.shared_bill.title,
                    shareUrl: res.data.share_url,
                    plainPassword: res.data.plain_password,
                    requireOtp,
                });
            }

            setTitle('');
            setReferenceNo('');
            setAmountNpr('');
            setNotes('');
            setFile(null);
            onCreated();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to upload shared bill.');
        } finally {
            setBusy(false);
        }
    };

    const copyBundle = async () => {
        if (!createdBundle) return;
        const text = createdBundle.plainPassword
            ? `Bill: ${createdBundle.title}\nLink: ${createdBundle.shareUrl}\nPassword: ${createdBundle.plainPassword}`
            : `Bill: ${createdBundle.title}\nLink: ${createdBundle.shareUrl}\n(A fresh one-time code will be emailed when opened)`;
        await navigator.clipboard.writeText(text);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    return (
        <form onSubmit={handleSubmit} className="card space-y-4">
            <div className="chead mb-0">
                <h2>Upload & Share Client Bill (Standalone)</h2>
                <p>
                    Upload any PDF or image bill strictly to share with a client using a random password — does not
                    create ledger or VAT entries.
                </p>
            </div>

            {error && <div className="alert alert--bad">{error}</div>}

            {createdBundle && (
                <div className="rounded-lg border border-amber-300 bg-amber-50/70 dark:bg-amber-950/20 p-3.5 space-y-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="text-xs bold uppercase tracking-wide text-amber-800 dark:text-amber-300">
                            Client Share Ready — {createdBundle.title}
                        </span>
                        <button type="button" onClick={copyBundle} className="btn btn--sm btn--primary">
                            {copied ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                            {copied ? 'Copied' : 'Copy Link & Password'}
                        </button>
                    </div>
                    <div className="text-xs space-y-1">
                        <div className="break-all font-mono">{createdBundle.shareUrl}</div>
                        {createdBundle.plainPassword ? (
                            <div className="flex items-center gap-2">
                                <span className="muted">Random Password:</span>
                                <span className="font-mono text-base bold tracking-widest px-2 py-0.5 rounded bg-[var(--bg)] border border-[var(--line)]">
                                    {createdBundle.plainPassword}
                                </span>
                            </div>
                        ) : (
                            <div className="muted">Email OTP mode enabled — client will request an email code when opening.</div>
                        )}
                    </div>
                </div>
            )}

            <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                <div className="md:col-span-3">
                    <label className="field-label">Existing Client (Optional)</label>
                    <select value={clientId} onChange={(e) => onSelectClient(e.target.value)} className="select w-full">
                        <option value="">Select Existing Client</option>
                        {clients.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="md:col-span-3">
                    <label className="field-label">Recipient / Client Name *</label>
                    <input
                        required
                        placeholder="e.g. Example Client"
                        value={recipientName}
                        onChange={(e) => setRecipientName(e.target.value)}
                        className="input w-full"
                    />
                </div>
                <div className="md:col-span-3">
                    <label className="field-label">Client Email (for OTP / Email)</label>
                    <input
                        type="email"
                        placeholder="e.g. accounts@client.com"
                        value={recipientEmail}
                        onChange={(e) => setRecipientEmail(e.target.value)}
                        className="input w-full"
                    />
                </div>
                <div className="md:col-span-3">
                    <label className="field-label">Bill Title *</label>
                    <input
                        required
                        placeholder="e.g. Oct Hosting Bill"
                        value={title}
                        onChange={(e) => setTitle(e.target.value)}
                        className="input w-full"
                    />
                </div>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                <div className="md:col-span-2">
                    <label className="field-label">Ref / Bill #</label>
                    <input
                        placeholder="e.g. REF-102"
                        value={referenceNo}
                        onChange={(e) => setReferenceNo(e.target.value)}
                        className="input font-mono w-full"
                    />
                </div>
                <div className="md:col-span-4">
                    <label className="field-label">Bill Date (BS / AD)</label>
                    <DualDateInput value={billDate} onChange={setBillDate} ariaLabel="Shared bill date" />
                </div>
                <div className="md:col-span-3">
                    <label className="field-label">Amount (NPR)</label>
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="e.g. 5000.00"
                        value={amountNpr}
                        onChange={(e) => setAmountNpr(e.target.value)}
                        className="input font-mono text-right w-full"
                    />
                </div>
                <div className="md:col-span-3">
                    <label className="field-label">Bill File (PDF / Image) *</label>
                    <input
                        type="file"
                        required
                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                        onChange={(e) => setFile(e.target.files?.[0] || null)}
                        className="input text-xs w-full pt-2"
                    />
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                <div className="flex flex-wrap items-center gap-4 text-xs">
                    <label className="flex items-center gap-1.5 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={shareImmediately}
                            onChange={(e) => setShareImmediately(e.target.checked)}
                        />
                        <span>Generate random password link immediately</span>
                    </label>
                    {shareImmediately && (
                        <>
                            <label className="flex items-center gap-1.5">
                                <span className="muted">Expires (days):</span>
                                <input
                                    type="number"
                                    min="1"
                                    max="365"
                                    value={expiresDays}
                                    onChange={(e) => setExpiresDays(e.target.value)}
                                    className="input !w-20 !py-1"
                                />
                            </label>
                            <label className="flex items-center gap-1.5 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={requireOtp}
                                    onChange={(e) => setRequireOtp(e.target.checked)}
                                />
                                <span>Require fresh Email OTP per open</span>
                            </label>
                            <label className="flex items-center gap-1.5 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={sendEmail}
                                    onChange={(e) => setSendEmail(e.target.checked)}
                                />
                                <span>Email client now</span>
                            </label>
                        </>
                    )}
                </div>

                <button type="submit" disabled={busy} className="btn btn--primary">
                    <Upload className="w-4 h-4" />
                    {busy ? 'Uploading...' : shareImmediately ? 'Upload & Generate Share Link' : 'Upload Bill'}
                </button>
            </div>
        </form>
    );
}
