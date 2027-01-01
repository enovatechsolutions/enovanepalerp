import { useState } from 'react';
import { Download, Eye, Share2, Trash2, Upload } from 'lucide-react';
import { apiRequest, ApiError, getAuthToken } from '../lib/api';
import { useAuth } from '../context/AuthContext';
import { AttachmentRecord } from '../types';
import { AttachmentPreviewModal } from './AttachmentPreviewModal';
import { ShareBillModal, ShareTargetAttachment } from './ShareBillModal';

interface AttachmentCellProps {
    entityType:
        | 'sales_invoice'
        | 'purchase_invoice'
        | 'credit_note'
        | 'debit_note'
        | 'payment'
        | 'journal_entry'
        | 'vat_return'
        | 'advance_tax_installment'
        | 'expense_claim'
        | 'bank_statement'
        | 'shared_bill';
    entityId: number;
    attachments?: AttachmentRecord[];
    canUpload?: boolean;
    canShare?: boolean;
    shareContext?: {
        title: string;
        defaultRecipientName?: string;
        defaultRecipientEmail?: string | null;
    };
    onUploaded?: () => void;
}

export function AttachmentCell({
    entityType,
    entityId,
    attachments = [],
    canUpload = false,
    canShare = false,
    shareContext,
    onUploaded,
}: AttachmentCellProps) {
    const { user, isAdmin } = useAuth();
    const [busy, setBusy] = useState(false);
    const [deletingId, setDeletingId] = useState<number | null>(null);
    const [previewAttachment, setPreviewAttachment] = useState<AttachmentRecord | null>(null);
    const [shareTarget, setShareTarget] = useState<ShareTargetAttachment | null>(null);

    const handleUpload = async (file: File | undefined) => {
        if (!file) return;
        setBusy(true);
        const fd = new FormData();
        fd.append('type', entityType);
        fd.append('id', String(entityId));
        fd.append('file', file);
        try {
            await apiRequest('/attachments', { method: 'POST', body: fd });
            onUploaded?.();
        } catch (err) {
            window.alert(err instanceof ApiError ? err.message : 'File upload failed');
        } finally {
            setBusy(false);
        }
    };

    const handleDownload = async (att: AttachmentRecord) => {
        const token = getAuthToken();
        const res = await fetch(`/api/v1/attachments/${att.id}/download`, {
            headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) return;
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = att.file_name;
        a.click();
        URL.revokeObjectURL(url);
    };

    const handleDelete = async (att: AttachmentRecord) => {
        if (!window.confirm(`Remove attachment "${att.file_name}"?`)) {
            return;
        }
        setDeletingId(att.id);
        try {
            await apiRequest(`/attachments/${att.id}`, { method: 'DELETE' });
            if (previewAttachment?.id === att.id) {
                setPreviewAttachment(null);
            }
            onUploaded?.();
        } catch (err) {
            window.alert(err instanceof ApiError ? err.message : 'Failed to remove attachment');
        } finally {
            setDeletingId(null);
        }
    };

    const shareAllowedType = entityType === 'sales_invoice' || entityType === 'shared_bill';

    return (
        <>
            <div className="flex flex-wrap items-center gap-1 no-print">
                {attachments.map((att) => {
                    const latestShare = att.bill_shares?.[0] ?? null;
                    return (
                        <div
                            key={att.id}
                            className="inline-flex items-center gap-1 text-[11px] px-1.5 py-0.5 rounded bg-[var(--bg-2)] border border-[var(--line)]"
                        >
                            <button
                                type="button"
                                onClick={() => setPreviewAttachment(att)}
                                className="inline-flex items-center gap-1 hover:underline"
                                title={`Preview ${att.file_name}`}
                            >
                                <Eye className="w-3 h-3 shrink-0" />
                                <span className="max-w-[90px] truncate">{att.file_name}</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => handleDownload(att)}
                                className="opacity-70 hover:opacity-100"
                                title={`Download ${att.file_name}`}
                            >
                                <Download className="w-3 h-3 shrink-0" />
                            </button>
                            {canShare && shareAllowedType && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setShareTarget({
                                            attachmentId: att.id,
                                            fileName: att.file_name,
                                            title: shareContext?.title || att.file_name,
                                            defaultRecipientName: shareContext?.defaultRecipientName,
                                            defaultRecipientEmail: shareContext?.defaultRecipientEmail,
                                            latestShare,
                                        })
                                    }
                                    className="inline-flex items-center gap-0.5 text-[var(--accent)] hover:underline ml-0.5"
                                    title={
                                        latestShare
                                            ? `Shared (${latestShare.view_count} views) — manage password/link`
                                            : 'Share bill with random password'
                                    }
                                >
                                    <Share2 className="w-3 h-3 shrink-0" />
                                    {latestShare && !latestShare.revoked_at ? (
                                        <span>{latestShare.view_count}v</span>
                                    ) : null}
                                </button>
                            )}
                            {canUpload && (isAdmin || att.uploaded_by === user?.id) && (
                                <button
                                    type="button"
                                    disabled={deletingId === att.id}
                                    onClick={() => handleDelete(att)}
                                    className="opacity-65 hover:opacity-100 hover:text-rose-600 disabled:opacity-30 ml-0.5"
                                    title={`Remove ${att.file_name}`}
                                >
                                    <Trash2 className="w-3 h-3 shrink-0" />
                                </button>
                            )}
                        </div>
                    );
                })}
                {canUpload && (
                    <label className="btn btn--sm cursor-pointer !py-0.5 !px-2 text-[11px]">
                        <Upload className="w-3 h-3" /> {busy ? '...' : 'Doc'}
                        <input
                            type="file"
                            disabled={busy}
                            className="hidden"
                            onChange={(e) => {
                                handleUpload(e.target.files?.[0]);
                                e.target.value = '';
                            }}
                        />
                    </label>
                )}
            </div>

            <AttachmentPreviewModal attachment={previewAttachment} onClose={() => setPreviewAttachment(null)} />
            <ShareBillModal
                target={shareTarget}
                onClose={() => setShareTarget(null)}
                onChanged={onUploaded}
            />
        </>
    );
}
