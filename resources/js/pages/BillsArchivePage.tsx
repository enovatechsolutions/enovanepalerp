import { useCallback, useEffect, useState } from 'react';
import { Download, Eye, Lock, RefreshCw, Search, Share2, Trash2 } from 'lucide-react';
import { AttachmentPreviewModal } from '../components/AttachmentPreviewModal';
import { PageHeader } from '../components/PageHeader';
import { QuickSharedBillForm } from '../components/QuickSharedBillForm';
import { ShareBillModal, ShareTargetAttachment } from '../components/ShareBillModal';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney, getAuthToken } from '../lib/api';
import { BillArchiveRow, Client, FiscalYear } from '../types';

export function BillsArchivePage() {
    const { hasPermission } = useAuth();
    const canShare = hasPermission('bills.share');

    const [sourceType, setSourceType] = useState<'all' | 'sales_invoice' | 'purchase_invoice' | 'shared_bill'>('all');
    const [vatPeriod, setVatPeriod] = useState('');
    const [search, setSearch] = useState('');
    const [rows, setRows] = useState<BillArchiveRow[]>([]);
    const [summary, setSummary] = useState({
        sales_count: 0,
        purchase_count: 0,
        shared_count: 0,
        active_shares_count: 0,
    });
    const [clients, setClients] = useState<Client[]>([]);
    const [fiscalYears, setFiscalYears] = useState<FiscalYear[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const [previewAttachment, setPreviewAttachment] = useState<{
        id: number;
        file_name: string;
        mime_type: string | null;
    } | null>(null);
    const [shareTarget, setShareTarget] = useState<ShareTargetAttachment | null>(null);

    const loadArchive = useCallback(async () => {
        setLoading(true);
        setError(null);
        const params = new URLSearchParams();
        if (sourceType !== 'all') params.set('source_type', sourceType);
        if (vatPeriod) params.set('vat_period', vatPeriod);
        if (search.trim()) params.set('search', search.trim());

        try {
            const res = await apiRequest<{
                data: {
                    rows: BillArchiveRow[];
                    summary: typeof summary;
                };
            }>(`/bills-archive?${params.toString()}`);
            setRows(res.data.rows);
            setSummary(res.data.summary);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to load bills archive.');
        } finally {
            setLoading(false);
        }
    }, [sourceType, vatPeriod, search]);

    useEffect(() => {
        apiRequest<{ data: Client[] }>('/clients').then((r) => setClients(r.data)).catch(() => {});
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years').then((r) => setFiscalYears(r.data)).catch(() => {});
    }, []);

    useEffect(() => {
        loadArchive();
    }, [loadArchive]);

    const periods = fiscalYears.flatMap((fy) => fy.periods || []);

    const handleDownload = async (row: BillArchiveRow) => {
        const token = getAuthToken();
        const res = await fetch(`/api/v1/attachments/${row.attachment_id}/download`, {
            headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) return;
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = row.file_name;
        a.click();
        URL.revokeObjectURL(url);
    };

    const deleteStandalone = async (row: BillArchiveRow) => {
        if (row.source_type !== 'shared_bill') return;
        if (!window.confirm(`Delete standalone shared bill "${row.title}" and revoke its link?`)) return;
        try {
            await apiRequest(`/shared-bills/${row.entity_id}`, { method: 'DELETE' });
            loadArchive();
        } catch (err) {
            window.alert(err instanceof ApiError ? err.message : 'Failed to delete shared bill.');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Sales & Purchase Bills Archive"
                subtitle="Inspect all uploaded Sales Bills, Purchase Bills, and standalone Client Shared Bills in one place, and manage password-protected client share links."
                actions={
                    <button type="button" onClick={loadArchive} className="btn btn--sm">
                        <RefreshCw className="w-3.5 h-3.5" /> Refresh
                    </button>
                }
            />

            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div className="card">
                    <div className="eyebrow">Sales Invoice Bills</div>
                    <div className="text-2xl bold mt-1 font-mono">{summary.sales_count}</div>
                </div>
                <div className="card">
                    <div className="eyebrow">Purchase Bills (Internal)</div>
                    <div className="text-2xl bold mt-1 font-mono">{summary.purchase_count}</div>
                </div>
                <div className="card">
                    <div className="eyebrow">Quick Shared Bills</div>
                    <div className="text-2xl bold mt-1 font-mono">{summary.shared_count}</div>
                </div>
                <div className="card">
                    <div className="eyebrow">Active Client Links</div>
                    <div className="text-2xl bold mt-1 font-mono text-[var(--accent)]">
                        {summary.active_shares_count}
                    </div>
                </div>
            </div>

            {canShare && <QuickSharedBillForm clients={clients} onCreated={loadArchive} />}

            <div className="card space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Tabs
                        value={sourceType}
                        onChange={setSourceType}
                        ariaLabel="Bills filter"
                        items={[
                            { key: 'all', label: 'All Bills', count: rows.length },
                            { key: 'sales_invoice', label: 'Sales Bills' },
                            { key: 'purchase_invoice', label: 'Purchase Bills' },
                            { key: 'shared_bill', label: 'Quick Shared Bills' },
                        ]}
                    />

                    <div className="flex flex-wrap items-center gap-2">
                        <select
                            value={vatPeriod}
                            onChange={(e) => setVatPeriod(e.target.value)}
                            className="select !w-44"
                        >
                            <option value="">All BS Months</option>
                            {periods.map((p) => (
                                <option key={p.id} value={p.period_code}>
                                    {p.period_code} · {p.month_name}
                                </option>
                            ))}
                        </select>
                        <div className="relative">
                            <Search className="w-3.5 h-3.5 absolute left-2.5 top-1/2 -translate-y-1/2 muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Search client, vendor, #..."
                                className="input !pl-8 !w-56"
                            />
                        </div>
                    </div>
                </div>

                {error && <div className="alert alert--bad">{error}</div>}
            </div>

            <section className="card card--flush">
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Bill / Ref #</th>
                                <th>Client / Vendor</th>
                                <th className="hide-sm">Date (BS / AD)</th>
                                <th className="r">Amount (NPR)</th>
                                <th>Uploaded Document</th>
                                <th>Client Share Status</th>
                                <th className="r">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan={8} className="text-center py-8 muted">
                                        Loading bills archive...
                                    </td>
                                </tr>
                            ) : rows.length === 0 ? (
                                <tr>
                                    <td colSpan={8} className="text-center py-8 muted">
                                        No uploaded bills match the selected filters yet.
                                    </td>
                                </tr>
                            ) : (
                                rows.map((row) => (
                                    <tr key={row.attachment_id}>
                                        <td>
                                            <span
                                                className={`pill ${
                                                    row.source_type === 'sales_invoice'
                                                        ? 'pill--good'
                                                        : row.source_type === 'purchase_invoice'
                                                          ? 'pill--warn'
                                                          : 'pill--info'
                                                }`}
                                            >
                                                {row.source_label}
                                            </span>
                                        </td>
                                        <td className="font-mono bold">{row.reference_no || row.title}</td>
                                        <td>
                                            <div className="bold">{row.party_name}</div>
                                            {row.party_email && <div className="text-[11px] muted">{row.party_email}</div>}
                                        </td>
                                        <td className="hide-sm font-mono text-[12px]">
                                            {row.bs_date ? (
                                                <>
                                                    <div>{row.bs_date}</div>
                                                    <div className="muted">{row.bill_date}</div>
                                                </>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="r font-mono">
                                            {row.amount_npr !== null ? formatMoney(row.amount_npr, 'NPR') : '—'}
                                        </td>
                                        <td>
                                            <div className="text-xs font-mono truncate max-w-[180px]" title={row.file_name}>
                                                {row.file_name}
                                            </div>
                                            {row.uploaded_by && (
                                                <div className="text-[11px] muted">by {row.uploaded_by}</div>
                                            )}
                                        </td>
                                        <td>
                                            {!row.can_share ? (
                                                <span className="inline-flex items-center gap-1 text-[11px] muted">
                                                    <Lock className="w-3 h-3" /> Internal Only
                                                </span>
                                            ) : row.latest_share ? (
                                                <div className="text-[11px] space-y-0.5">
                                                    <span
                                                        className={`pill ${
                                                            row.latest_share.status === 'active'
                                                                ? 'pill--good'
                                                                : row.latest_share.status === 'expired'
                                                                  ? 'pill--warn'
                                                                  : 'pill--bad'
                                                        }`}
                                                    >
                                                        {row.latest_share.status}
                                                    </span>
                                                    <div className="muted">
                                                        {row.latest_share.view_count} views · {row.latest_share.download_count}{' '}
                                                        downloads
                                                    </div>
                                                </div>
                                            ) : (
                                                <span className="pill pill--plain">Not Shared</span>
                                            )}
                                        </td>
                                        <td className="r space-x-1 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPreviewAttachment({
                                                        id: row.attachment_id,
                                                        file_name: row.file_name,
                                                        mime_type: row.mime_type,
                                                    })
                                                }
                                                className="btn btn--sm"
                                                title="Preview bill in browser"
                                            >
                                                <Eye className="w-3.5 h-3.5" /> View
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleDownload(row)}
                                                className="btn btn--sm"
                                                title="Download file"
                                            >
                                                <Download className="w-3.5 h-3.5" />
                                            </button>
                                            {canShare && row.can_share && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setShareTarget({
                                                            attachmentId: row.attachment_id,
                                                            fileName: row.file_name,
                                                            title: row.title,
                                                            defaultRecipientName: row.party_name,
                                                            defaultRecipientEmail: row.party_email,
                                                            latestShare: row.latest_share
                                                                ? {
                                                                      id: row.latest_share.id,
                                                                      status: row.latest_share.status,
                                                                      share_url: row.latest_share.share_url,
                                                                      recipient_name: row.latest_share.recipient_name,
                                                                      recipient_email: row.latest_share.recipient_email,
                                                                      require_email_otp:
                                                                          row.latest_share.require_email_otp,
                                                                      view_count: row.latest_share.view_count,
                                                                      download_count: row.latest_share.download_count,
                                                                      revoked_at: row.latest_share.revoked_at,
                                                                      expires_at: row.latest_share.expires_at,
                                                                  }
                                                                : null,
                                                        })
                                                    }
                                                    className="btn btn--sm btn--primary"
                                                >
                                                    <Share2 className="w-3.5 h-3.5" />{' '}
                                                    {row.latest_share ? 'Manage' : 'Share'}
                                                </button>
                                            )}
                                            {canShare && row.source_type === 'shared_bill' && (
                                                <button
                                                    type="button"
                                                    onClick={() => deleteStandalone(row)}
                                                    className="btn btn--sm btn--danger"
                                                    title="Delete standalone bill"
                                                >
                                                    <Trash2 className="w-3.5 h-3.5" />
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            <AttachmentPreviewModal attachment={previewAttachment} onClose={() => setPreviewAttachment(null)} />
            <ShareBillModal target={shareTarget} onClose={() => setShareTarget(null)} onChanged={loadArchive} />
        </div>
    );
}
