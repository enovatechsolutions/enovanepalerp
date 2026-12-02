import { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { apiRequest } from '../lib/api';

interface AuditRow {
    id: number;
    event: string;
    auditable_type: string | null;
    auditable_id: number | null;
    ip_address: string | null;
    created_at: string;
    user?: { name: string; email: string } | null;
    new_values?: Record<string, unknown> | null;
}

export function AuditLogsPage() {
    const [logs, setLogs] = useState<AuditRow[]>([]);

    useEffect(() => {
        apiRequest<{ data: AuditRow[] }>('/audit-logs').then((r) => setLogs(r.data));
    }, []);

    return (
        <div className="space-y-6">
            <PageHeader
                title="Audit Logs"
                subtitle="Immutable append-only activity log of authentication, settings, postings, and reversals."
            />

            <section className="card card--flush">
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th className="hide-sm">Timestamp</th>
                                <th>User</th>
                                <th>Event</th>
                                <th className="hide-sm">Target</th>
                                <th className="hide-sm">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            {logs.length === 0 ? (
                                <tr>
                                    <td colSpan={5} className="text-center py-8 muted">
                                        No audit log entries yet.
                                    </td>
                                </tr>
                            ) : (
                                logs.map((l) => (
                                    <tr key={l.id}>
                                        <td className="muted font-mono text-xs m-sub">
                                            {new Date(l.created_at).toLocaleString()}
                                        </td>
                                        <td className="m-main">{l.user?.name ?? 'System'}</td>
                                        <td className="m-tag">
                                            <span className="pill pill--accent font-mono">{l.event}</span>
                                        </td>
                                        <td className="muted font-mono text-xs m-end">
                                            {l.auditable_type ? `${l.auditable_type.split('\\').pop()} #${l.auditable_id}` : '—'}
                                        </td>
                                        <td className="muted font-mono text-xs max-w-md truncate hide-sm">
                                            {l.new_values ? JSON.stringify(l.new_values) : '—'}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    );
}
