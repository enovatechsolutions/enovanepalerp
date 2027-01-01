import React, { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Download, FileText, KeyRound, Lock, Mail, ShieldAlert, Unlock } from 'lucide-react';
import { formatMoney } from '../lib/api';
import { usePageTitle } from '../lib/usePageTitle';

interface PublicMetadata {
    company_name: string;
    company_legal_name: string;
    pan_number: string | null;
    address: string | null;
    phone: string | null;
    status: 'active' | 'expired' | 'revoked';
    expires_at?: string | null;
    require_email_otp?: boolean;
    masked_email?: string | null;
}

interface UnlockedAccess {
    title: string;
    reference_no: string | null;
    bill_date: string | null;
    bs_date: string | null;
    amount_npr: string | null;
    recipient_name: string | null;
    file_name: string;
    mime_type: string | null;
    view_url: string;
    download_url: string;
    expires_in_minutes: number;
}

export function SharedBillPublicPage() {
    const { token } = useParams<{ token: string }>();

    const [meta, setMeta] = useState<PublicMetadata | null>(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);

    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [otpSending, setOtpSending] = useState(false);
    const [otpMessage, setOtpMessage] = useState<string | null>(null);
    const [unlockError, setUnlockError] = useState<string | null>(null);
    const [unlocked, setUnlocked] = useState<UnlockedAccess | null>(null);

    usePageTitle(meta ? `${meta.company_legal_name} — Shared Bill` : 'Shared Bill');

    useEffect(() => {
        if (!token) return;
        setLoading(true);
        setLoadError(null);
        fetch(`/api/v1/public/bill-shares/${encodeURIComponent(token)}`, {
            headers: { Accept: 'application/json' },
        })
            .then(async (res) => {
                const payload = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(payload.message || 'Shared bill link not found.');
                }
                setMeta(payload.data);
            })
            .catch((err) => {
                setLoadError(err instanceof Error ? err.message : 'Unable to load shared bill.');
            })
            .finally(() => setLoading(false));
    }, [token]);

    const handleRequestOtp = async () => {
        if (!token) return;
        setOtpSending(true);
        setUnlockError(null);
        setOtpMessage(null);
        try {
            const res = await fetch(`/api/v1/public/bill-shares/${encodeURIComponent(token)}/request-otp`, {
                method: 'POST',
                headers: { Accept: 'application/json' },
            });
            const payload = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(payload.message || 'Could not send verification code.');
            }
            setOtpMessage(
                `${payload.data?.message || 'Verification code sent.'}${
                    payload.data?.masked_email ? ` (${payload.data.masked_email})` : ''
                }`
            );
        } catch (err) {
            setUnlockError(err instanceof Error ? err.message : 'Could not send verification code.');
        } finally {
            setOtpSending(false);
        }
    };

    const handleUnlock = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!token) return;
        setBusy(true);
        setUnlockError(null);
        try {
            const res = await fetch(`/api/v1/public/bill-shares/${encodeURIComponent(token)}/unlock`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ password }),
            });
            const payload = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(payload.message || 'Incorrect password.');
            }
            setUnlocked(payload.data);
            setPassword('');
        } catch (err) {
            setUnlockError(err instanceof Error ? err.message : 'Failed to unlock document.');
        } finally {
            setBusy(false);
        }
    };

    const isPdf =
        unlocked &&
        ((unlocked.mime_type || '').includes('pdf') || unlocked.file_name.toLowerCase().endsWith('.pdf'));
    const isImage =
        unlocked &&
        ((unlocked.mime_type || '').startsWith('image/') ||
            /\.(jpg|jpeg|png|webp|gif)$/i.test(unlocked.file_name));

    return (
        <div className="min-h-screen py-10 px-4" style={{ background: 'var(--bg)' }}>
            <div className="max-w-3xl mx-auto space-y-5">
                {loading && (
                    <div className="card text-center py-12 muted text-sm">Loading shared bill details...</div>
                )}

                {loadError && <div className="alert alert--bad">{loadError}</div>}

                {meta && (
                    <>
                        <div className="card space-y-4">
                            <div className="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--line)] pb-4">
                                <div>
                                    <div className="eyebrow">Secure Client Bill Portal</div>
                                    <h1 className="text-xl bold mt-0.5">{meta.company_legal_name}</h1>
                                    <div className="text-xs muted">
                                        {meta.pan_number ? `PAN/VAT: ${meta.pan_number}` : ''}
                                        {meta.address ? ` · ${meta.address}` : ''}
                                    </div>
                                </div>
                                <span
                                    className={`pill ${
                                        meta.status === 'active'
                                            ? 'pill--good'
                                            : meta.status === 'expired'
                                              ? 'pill--warn'
                                              : 'pill--bad'
                                    }`}
                                >
                                    {meta.status}
                                </span>
                            </div>

                            {(unlocked || meta.expires_at) && (
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm bg-[var(--bg-2)] rounded-lg p-3.5 border border-[var(--line)]">
                                    {unlocked && (
                                        <>
                                            <div>
                                                <div className="text-xs muted">Document</div>
                                                <div className="bold">{unlocked.title}</div>
                                                <div className="text-xs font-mono muted">{unlocked.file_name}</div>
                                            </div>
                                            <div>
                                                <div className="text-xs muted">Prepared For</div>
                                                <div className="bold">{unlocked.recipient_name || 'Client'}</div>
                                                {unlocked.bs_date && (
                                                    <div className="text-xs font-mono muted">
                                                        {unlocked.bs_date} BS ({unlocked.bill_date})
                                                    </div>
                                                )}
                                            </div>
                                            {unlocked.amount_npr && (
                                                <div>
                                                    <div className="text-xs muted">Bill Amount</div>
                                                    <div className="bold font-mono">
                                                        {formatMoney(unlocked.amount_npr, 'NPR')}
                                                    </div>
                                                </div>
                                            )}
                                        </>
                                    )}
                                    {meta.expires_at && (
                                        <div>
                                            <div className="text-xs muted">Link Valid Until</div>
                                            <div className="text-xs font-mono">
                                                {new Date(meta.expires_at).toLocaleString()}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {meta.status !== 'active' ? (
                                <div className="alert alert--bad flex items-center gap-2">
                                    <ShieldAlert className="w-4 h-4 shrink-0" />
                                    <span>
                                        {meta.status === 'revoked'
                                            ? 'This share link was revoked by the sender. Please request a fresh link.'
                                            : 'This share link has expired. Please request a new password link from the sender.'}
                                    </span>
                                </div>
                            ) : !unlocked ? (
                                <form onSubmit={handleUnlock} className="space-y-3 pt-1">
                                    {otpMessage && <div className="alert alert--good">{otpMessage}</div>}
                                    {unlockError && <div className="alert alert--bad">{unlockError}</div>}

                                    {meta.require_email_otp && (
                                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--line)] p-3 bg-[var(--bg-2)] text-xs">
                                            <div>
                                                <div className="bold">One-Time Email Verification Required</div>
                                                <div className="muted">
                                                    Send a fresh random code to{' '}
                                                    <strong>{meta.masked_email || 'client email'}</strong>.
                                                </div>
                                            </div>
                                            <button
                                                type="button"
                                                disabled={otpSending}
                                                onClick={handleRequestOtp}
                                                className="btn btn--sm"
                                            >
                                                <Mail className="w-3.5 h-3.5" />
                                                {otpSending ? 'Sending...' : 'Send One-Time Code'}
                                            </button>
                                        </div>
                                    )}

                                    <div className="space-y-1">
                                        <label className="field-label">
                                            {meta.require_email_otp ? 'One-Time Verification Code *' : 'Access Password *'}
                                        </label>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <div className="relative flex-1 min-w-[220px]">
                                                <KeyRound className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 muted" />
                                                <input
                                                    required
                                                    type="password"
                                                    value={password}
                                                    onChange={(e) => setPassword(e.target.value)}
                                                    placeholder={
                                                        meta.require_email_otp
                                                            ? 'Enter 6-character code from your email'
                                                            : 'Enter access password shared by sender'
                                                    }
                                                    className="input !pl-9 font-mono"
                                                />
                                            </div>
                                            <button type="submit" disabled={busy} className="btn btn--primary">
                                                <Unlock className="w-4 h-4" />
                                                {busy ? 'Verifying...' : 'Unlock & View Bill'}
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            ) : (
                                <div className="space-y-3">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex items-center gap-2 text-xs muted">
                                            <FileText className="w-4 h-4" />
                                            <span>
                                                Unlocked ({unlocked.file_name}) · temporary view expires in{' '}
                                                {unlocked.expires_in_minutes} mins
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <a href={unlocked.download_url} className="btn btn--sm btn--primary">
                                                <Download className="w-3.5 h-3.5" /> Download Bill
                                            </a>
                                            <button
                                                type="button"
                                                onClick={() => setUnlocked(null)}
                                                className="btn btn--sm"
                                            >
                                                <Lock className="w-3.5 h-3.5" /> Hide
                                            </button>
                                        </div>
                                    </div>

                                    <div className="rounded-lg border border-[var(--line)] bg-[var(--bg-2)] p-2 flex items-center justify-center min-h-[380px]">
                                        {isPdf ? (
                                            <iframe
                                                src={unlocked.view_url}
                                                title={unlocked.file_name}
                                                className="w-full h-[72vh] rounded bg-white"
                                            />
                                        ) : isImage ? (
                                            <img
                                                src={unlocked.view_url}
                                                alt={unlocked.file_name}
                                                className="max-w-full max-h-[72vh] object-contain rounded"
                                            />
                                        ) : (
                                            <a href={unlocked.download_url} className="btn btn--primary">
                                                <Download className="w-4 h-4" /> Download {unlocked.file_name}
                                            </a>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
