import { useEffect, useState } from 'react';
import { Download, FileText, X } from 'lucide-react';
import { getAuthToken } from '../lib/api';

interface AttachmentPreviewModalProps {
    attachment: {
        id: number;
        file_name: string;
        mime_type?: string | null;
    } | null;
    onClose: () => void;
}

export function AttachmentPreviewModal({ attachment, onClose }: AttachmentPreviewModalProps) {
    const [blobUrl, setBlobUrl] = useState<string | null>(null);
    const [resolvedMime, setResolvedMime] = useState<string>('');
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!attachment) {
            setBlobUrl(null);
            return;
        }

        let active = true;
        let currentUrl: string | null = null;
        setLoading(true);
        setError(null);
        setBlobUrl(null);

        const token = getAuthToken();
        fetch(`/api/v1/attachments/${attachment.id}/view`, {
            headers: token ? { Authorization: `Bearer ${token}` } : {},
        })
            .then(async (res) => {
                if (!res.ok) {
                    throw new Error(`Unable to load preview (${res.status})`);
                }
                const blob = await res.blob();
                if (!active) return;
                currentUrl = URL.createObjectURL(blob);
                setResolvedMime(attachment.mime_type || blob.type || '');
                setBlobUrl(currentUrl);
            })
            .catch((err) => {
                if (active) {
                    setError(err instanceof Error ? err.message : 'Preview failed');
                }
            })
            .finally(() => {
                if (active) setLoading(false);
            });

        return () => {
            active = false;
            if (currentUrl) {
                URL.revokeObjectURL(currentUrl);
            }
        };
    }, [attachment]);

    if (!attachment) return null;

    const handleDownload = async () => {
        const token = getAuthToken();
        const res = await fetch(`/api/v1/attachments/${attachment.id}/download`, {
            headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) return;
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = attachment.file_name;
        a.click();
        URL.revokeObjectURL(url);
    };

    const isPdf = resolvedMime.includes('pdf') || attachment.file_name.toLowerCase().endsWith('.pdf');
    const isImage =
        resolvedMime.startsWith('image/') || /\.(jpg|jpeg|png|webp|gif)$/i.test(attachment.file_name);

    return (
        <div
            className="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4"
            onClick={onClose}
        >
            <div
                className="card max-w-4xl w-full max-h-[90vh] flex flex-col gap-3"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-center justify-between gap-3 border-b border-[var(--line)] pb-3">
                    <div className="flex items-center gap-2 min-w-0">
                        <FileText className="w-4 h-4 shrink-0" />
                        <span className="bold truncate">{attachment.file_name}</span>
                    </div>
                    <div className="flex items-center gap-2 shrink-0">
                        <button type="button" onClick={handleDownload} className="btn btn--sm btn--primary">
                            <Download className="w-3.5 h-3.5" /> Download
                        </button>
                        <button type="button" onClick={onClose} className="btn btn--sm" aria-label="Close preview">
                            <X className="w-4 h-4" />
                        </button>
                    </div>
                </div>

                <div className="flex-1 min-h-[360px] overflow-auto bg-[var(--bg-2)] rounded-lg flex items-center justify-center p-2">
                    {loading && <div className="muted text-sm">Loading document preview...</div>}
                    {error && <div className="alert alert--bad">{error}</div>}
                    {!loading && !error && blobUrl && isPdf && (
                        <iframe
                            src={blobUrl}
                            title={attachment.file_name}
                            className="w-full h-[70vh] rounded border border-[var(--line)] bg-white"
                        />
                    )}
                    {!loading && !error && blobUrl && isImage && (
                        <img
                            src={blobUrl}
                            alt={attachment.file_name}
                            className="max-w-full max-h-[70vh] object-contain rounded shadow-sm"
                        />
                    )}
                    {!loading && !error && blobUrl && !isPdf && !isImage && (
                        <div className="text-center space-y-3 p-6">
                            <div className="muted text-sm">
                                Inline browser preview is available for PDF and image files. Use Download to open{' '}
                                <strong>{attachment.file_name}</strong>.
                            </div>
                            <button type="button" onClick={handleDownload} className="btn btn--primary">
                                <Download className="w-4 h-4" /> Download File
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
