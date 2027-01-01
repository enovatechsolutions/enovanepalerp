import React, { useEffect, useState } from 'react';
import { Check, Copy, KeyRound, Mail, RefreshCw, ShieldAlert, Share2, X } from 'lucide-react';
import { apiRequest, ApiError } from '../lib/api';
import { BillShareRecord } from '../types';

export interface ShareTargetAttachment {
    attachmentId: number;
    fileName: string;
    title: string;
    defaultRecipientName?: string;
    defaultRecipientEmail?: string | null;
    latestShare?: Partial<BillShareRecord> | null;
}

interface ShareBillModalProps {
    target: ShareTargetAttachment | null;
    onClose: () => void;
    onChanged?: () => void;
}

export function ShareBillModal({ target, onClose, onChanged }: ShareBillModalProps) {
    const [recipientName, setRecipientName] = useState('');
    const [recipientEmail, setRecipientEmail] = useState('');
    const [expiresDays, setExpiresDays] = useState('15');
    const [requireOtp, setRequireOtp] = useState(false);
    const [sendEmail, setSendEmail] = useState(false);

    const [activeShare, setActiveShare] = useState<Partial<BillShareRecord> | null>(null);
    const [shareUrl, setShareUrl] = useState<string>('');
    const [plainPassword, setPlainPassword] = useState<string | null>(null);
    const [copied, setCopied] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    useEffect(() => {
        if (!target) return;
        const latest = target.latestShare ?? null;
        setActiveShare(latest);
        setRecipientName(latest?.recipient_name || target.defaultRecipientName || '');
        setRecipientEmail(latest?.recipient_email || target.defaultRecipientEmail || '');
        setRequireOtp(Boolean(latest?.require_email_otp));
        setExpiresDays('15');
        setSendEmail(false);
        setPlainPassword(null);
        setError(null);
        setNotice(null);
        setCopied(null);
        setShareUrl(
            latest?.share_url ||
                (latest?.share_token ? `${window.location.origin}/shared-bill/${latest.share_token}` : '')
        );
    }, [target]);

    if (!target) return null;

    const copyText = async (label: string, text: string) => {
        await navigator.clipboard.writeText(text);
        setCopied(label);
        setTimeout(() => setCopied(null), 2000);
    };

    const handleCreateShare = async (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const res = await apiRequest<{
                data: {
                    share: BillShareRecord;
                    plain_password: string | null;
                    share_url: string;
                    email_sent: boolean;
                };
            }>('/bill-shares', {
                method: 'POST',
                body: JSON.stringify({
                    attachment_id: target.attachmentId,
                    recipient_name: recipientName || null,
                    recipient_email: recipientEmail || null,
                    expires_in_days: Number(expiresDays) || 15,
                    require_email_otp: requireOtp,
                    send_email: sendEmail,
                }),
            });
            setActiveShare(res.data.share);
            setShareUrl(res.data.share_url);
            setPlainPassword(res.data.plain_password);
            setNotice(
                res.data.email_sent
                    ? `Share link created and emailed to ${recipientEmail}.`
                    : 'Share link & random password generated. Copy and send it to your client.'
            );
            onChanged?.();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create share link.');
        } finally {
            setBusy(false);
        }
    };

    const handleRotate = async (alsoEmail: boolean) => {
        if (!activeShare?.id) return;
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const res = await apiRequest<{
                data: {
                    share: BillShareRecord;
                    plain_password: string | null;
                    share_url: string;
                    email_sent: boolean;
                };
            }>(`/bill-shares/${activeShare.id}/rotate-password`, {
                method: 'POST',
                body: JSON.stringify({
                    recipient_email: recipientEmail || null,
                    expires_in_days: Number(expiresDays) || 15,
                    send_email: alsoEmail,
                }),
            });
            setActiveShare(res.data.share);
            setShareUrl(res.data.share_url);
            setPlainPassword(res.data.plain_password);
            setNotice(
                res.data.email_sent
                    ? `Fresh random password generated and emailed to ${recipientEmail}.`
                    : 'Fresh random password generated. Previous password is now invalid.'
            );
            onChanged?.();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to generate new password.');
        } finally {
            setBusy(false);
        }
    };

    const handleRevoke = async () => {
        if (!activeShare?.id) return;
        if (!window.confirm('Revoke this client bill share link? The client will no longer be able to view it.')) {
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const res = await apiRequest<{ data: BillShareRecord }>(`/bill-shares/${activeShare.id}/revoke`, {
                method: 'POST',
            });
            setActiveShare(res.data);
            setPlainPassword(null);
            setNotice('Share link revoked.');
            onChanged?.();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to revoke link.');
        } finally {
            setBusy(false);
        }
    };

    const effectiveStatus =
        activeShare?.status ??
        (activeShare?.revoked_at
            ? 'revoked'
            : activeShare?.expires_at && new Date(activeShare.expires_at) < new Date()
              ? 'expired'
              : activeShare?.id
                ? 'active'
                : null);

    const whatsappSnippet = plainPassword
        ? `Bill: ${target.title}\nLink: ${shareUrl}\nPassword: ${plainPassword}`
        : `Bill: ${target.title}\nLink: ${shareUrl}\n(Verification code will be emailed when opened)`;

    return (
        <div className="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4" onClick={onClose}>
            <div
                className="card max-w-xl w-full max-h-[90vh] overflow-auto space-y-4"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-start justify-between gap-3 border-b border-[var(--line)] pb-3">
                    <div>
                        <div className="eyebrow">Password-Protected Client Share</div>
                        <h3 className="text-base bold mt-0.5">{target.title}</h3>
                        <div className="text-xs muted font-mono">{target.fileName}</div>
                    </div>
                    <button type="button" onClick={onClose} className="btn btn--sm" aria-label="Close share modal">
                        <X className="w-4 h-4" />
                    </button>
                </div>

                {error && <div className="alert alert--bad">{error}</div>}
                {notice && <div className="alert alert--good">{notice}</div>}

                {plainPassword && shareUrl && (
                    <div className="rounded-lg border border-amber-300 bg-amber-50/70 dark:bg-amber-950/20 p-3.5 space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs bold uppercase tracking-wide text-amber-800 dark:text-amber-300">
                                Share Credentials (shown once)
                            </span>
                            <button
                                type="button"
                                onClick={() => copyText('bundle', whatsappSnippet)}
                                className="btn btn--sm btn--primary"
                            >
                                {copied === 'bundle' ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                                {copied === 'bundle' ? 'Copied' : 'Copy Link & Password'}
                            </button>
                        </div>
                        <div className="text-xs space-y-1">
                            <div className="break-all">
                                <span className="muted">Link:</span>{' '}
                                <span className="font-mono">{shareUrl}</span>
                            </div>
                            <div className="flex items-center gap-2">
                                <span className="muted">Random Password:</span>
                                <span className="font-mono text-base bold tracking-widest px-2 py-0.5 rounded bg-[var(--bg)] border border-[var(--line)]">
                                    {plainPassword}
                                </span>
                            </div>
                        </div>
                    </div>
                )}

                {activeShare?.id && (
                    <div className="rounded-lg border border-[var(--line)] bg-[var(--bg-2)] p-3 space-y-2 text-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                                <span
                                    className={`pill ${
                                        effectiveStatus === 'active'
                                            ? 'pill--good'
                                            : effectiveStatus === 'expired'
                                              ? 'pill--warn'
                                              : 'pill--bad'
                                    }`}
                                >
                                    {effectiveStatus}
                                </span>
                                <span className="muted">
                                    Views: <strong>{activeShare.view_count ?? 0}</strong> · Downloads:{' '}
                                    <strong>{activeShare.download_count ?? 0}</strong>
                                </span>
                            </div>
                            {shareUrl && (
                                <button
                                    type="button"
                                    onClick={() => copyText('url', shareUrl)}
                                    className="btn btn--sm"
                                >
                                    {copied === 'url' ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
                                    {copied === 'url' ? 'Link Copied' : 'Copy Link'}
                                </button>
                            )}
                        </div>
                        {effectiveStatus === 'active' && (
                            <div className="flex flex-wrap items-center gap-2 pt-1">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => handleRotate(false)}
                                    className="btn btn--sm"
                                >
                                    <RefreshCw className="w-3.5 h-3.5" /> New Random Password
                                </button>
                                <button
                                    type="button"
                                    disabled={busy || !recipientEmail}
                                    onClick={() => handleRotate(true)}
                                    className="btn btn--sm"
                                    title={recipientEmail ? `Email to ${recipientEmail}` : 'Enter recipient email below'}
                                >
                                    <Mail className="w-3.5 h-3.5" /> Email New Password
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={handleRevoke}
                                    className="btn btn--sm btn--danger"
                                >
                                    <ShieldAlert className="w-3.5 h-3.5" /> Revoke
                                </button>
                            </div>
                        )}
                    </div>
                )}

                <form onSubmit={handleCreateShare} className="space-y-3 border-t border-[var(--line)] pt-3">
                    <div className="text-xs bold uppercase tracking-wide muted">
                        {activeShare?.id ? 'Create Fresh Share Link (Revokes Previous Link)' : 'Create Client Share Link'}
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label className="field-label">Client / Recipient Name *</label>
                            <input
                                required
                                value={recipientName}
                                onChange={(e) => setRecipientName(e.target.value)}
                                className="input w-full"
                                placeholder="e.g. Example Client"
                            />
                        </div>
                        <div>
                            <label className="field-label">Client Email (optional unless emailing)</label>
                            <input
                                type="email"
                                value={recipientEmail}
                                onChange={(e) => setRecipientEmail(e.target.value)}
                                className="input w-full"
                                placeholder="e.g. accounts@client.com"
                            />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3 items-center">
                        <div>
                            <label className="field-label">Expires After (Days)</label>
                            <input
                                type="number"
                                min="1"
                                max="365"
                                placeholder="15"
                                value={expiresDays}
                                onChange={(e) => setExpiresDays(e.target.value)}
                                className="input w-full font-mono"
                            />
                        </div>
                        <div className="space-y-2 pt-3 text-xs">
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={requireOtp}
                                    onChange={(e) => setRequireOtp(e.target.checked)}
                                />
                                <span>Require fresh Email OTP code on every open</span>
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={sendEmail}
                                    onChange={(e) => setSendEmail(e.target.checked)}
                                />
                                <span>Send link {requireOtp ? '' : '& random password '}by email now</span>
                            </label>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={onClose} className="btn btn--sm">
                            Close
                        </button>
                        <button type="submit" disabled={busy} className="btn btn--primary">
                            {activeShare?.id ? <KeyRound className="w-4 h-4" /> : <Share2 className="w-4 h-4" />}
                            {busy
                                ? 'Generating...'
                                : activeShare?.id
                                  ? 'Generate New Link & Password'
                                  : 'Generate Share Link & Password'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
