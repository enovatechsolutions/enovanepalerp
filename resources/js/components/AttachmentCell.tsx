import { useState } from 'react';
import { Download, Upload } from 'lucide-react';
import { apiRequest, ApiError, getAuthToken } from '../lib/api';
import { AttachmentRecord } from '../types';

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
        | 'bank_statement';
    entityId: number;
    attachments?: AttachmentRecord[];
    canUpload?: boolean;
    onUploaded?: () => void;
}

export function AttachmentCell({
    entityType,
    entityId,
    attachments = [],
    canUpload = false,
    onUploaded,
}: AttachmentCellProps) {
    const [busy, setBusy] = useState(false);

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

    return (
        <div className="flex flex-wrap items-center gap-1 no-print">
            {attachments.map((att) => (
                <button
                    key={att.id}
                    type="button"
                    onClick={() => handleDownload(att)}
                    className="inline-flex items-center gap-1 text-[11px] px-1.5 py-0.5 rounded bg-[var(--bg-2)] hover:underline"
                    title={att.file_name}
                >
                    <Download className="w-3 h-3 shrink-0" />
                    <span className="max-w-[90px] truncate">{att.file_name}</span>
                </button>
            ))}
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
    );
}
