import React, { useEffect, useState } from 'react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, AttachmentRecord } from '../types';

interface JournalLine {
    id?: number;
    account_id: number;
    account?: { id: number; code: string; name: string };
    description: string;
    debit_npr: string;
    credit_npr: string;
}

interface JournalEntry {
    id: number;
    entry_number: string;
    entry_date: string;
    bs_date: string;
    vat_period: string;
    description: string;
    status: string;
    total_debit_npr: string;
    total_credit_npr: string;
    lines: JournalLine[];
    attachments?: AttachmentRecord[];
}

interface LedgerRow {
    id: number;
    entry_number: string;
    entry_date: string;
    bs_date: string;
    description: string;
    debit_npr: string;
    credit_npr: string;
    running_balance_npr: string;
}

export function JournalsPage() {
    const { hasPermission } = useAuth();
    const canCreate = hasPermission('journals.create');
    const canPost = hasPermission('journals.post');
    const canReverse = hasPermission('journals.reverse');

    const [tab, setTab] = useState<'entries' | 'ledger'>('entries');
    const [entries, setEntries] = useState<JournalEntry[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [error, setError] = useState<string | null>(null);

    const [entryDate, setEntryDate] = useState(new Date().toISOString().slice(0, 10));
    const [description, setDescription] = useState('');
    const [lines, setLines] = useState<{ account_id: string; description: string; debit_npr: string; credit_npr: string }[]>([
        { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
        { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
    ]);

    const [ledgerAccountId, setLedgerAccountId] = useState('');
    const [ledgerData, setLedgerData] = useState<{ opening_balance_npr: string; closing_balance_npr: string; entries: LedgerRow[] } | null>(null);

    const load = () => {
        apiRequest<{ data: JournalEntry[] }>('/journal-entries').then((r) => setEntries(r.data));
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            const postable = r.data.filter((a) => a.sub_type !== 'header');
            setAccounts(postable);
            if (!ledgerAccountId && postable.length > 0) {
                setLedgerAccountId(String(postable[0].id));
            }
        });
    };

    useEffect(() => {
        load();
    }, []);

    useEffect(() => {
        if (tab === 'ledger' && ledgerAccountId) {
            apiRequest<{ opening_balance_npr: string; closing_balance_npr: string; entries: LedgerRow[] }>(
                `/general-ledger?account_id=${ledgerAccountId}`
            ).then(setLedgerData);
        }
    }, [tab, ledgerAccountId]);

    const totalDebit = lines.reduce((sum, l) => sum + Number(l.debit_npr || 0), 0);
    const totalCredit = lines.reduce((sum, l) => sum + Number(l.credit_npr || 0), 0);

    const submitEntry = async (e: React.FormEvent, postImmediately: boolean) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/journal-entries', {
                method: 'POST',
                body: JSON.stringify({
                    entry_date: entryDate,
                    description,
                    post_immediately: postImmediately,
                    lines: lines.map((l) => ({
                        account_id: Number(l.account_id),
                        description: l.description,
                        debit_npr: Number(l.debit_npr || 0),
                        credit_npr: Number(l.credit_npr || 0),
                    })),
                }),
            });
            setDescription('');
            setLines([
                { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
                { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
            ]);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create journal entry');
        }
    };

    const reverseEntry = async (id: number) => {
        const reason = window.prompt('Reason for reversal entry:');
        if (!reason) return;
        setError(null);
        try {
            await apiRequest(`/journal-entries/${id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({
                    reversal_date: new Date().toISOString().slice(0, 10),
                    reason,
                }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reverse entry');
        }
    };

    const postDraft = async (id: number) => {
        setError(null);
        try {
            await apiRequest(`/journal-entries/${id}/post`, { method: 'POST' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post entry');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Double-Entry Journals & General Ledger"
                subtitle="Immutable posted journals with balanced NPR debits/credits and reversal support."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Journals and Ledger"
                items={[
                    { key: 'entries', label: 'Journal Entries', count: entries.length },
                    { key: 'ledger', label: 'General Ledger' },
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {tab === 'entries' ? (
                <>
                    {canCreate && (
                        <form onSubmit={(e) => submitEntry(e, false)} className="card space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="chead mb-0">
                                    <h2>New Manual Journal Entry</h2>
                                    <p>Balanced NPR double-entry lines with instant or draft posting.</p>
                                </div>
                                <span
                                    className={`pill font-mono ${
                                        Math.abs(totalDebit - totalCredit) < 0.001 && totalDebit > 0 ? 'pill--good' : 'pill--warn'
                                    }`}
                                >
                                    Debit: {formatMoney(totalDebit)} | Credit: {formatMoney(totalCredit)}
                                </span>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3 items-start">
                                <DualDateInput
                                    required
                                    value={entryDate}
                                    onChange={setEntryDate}
                                    ariaLabel="Journal entry date"
                                />
                                <input
                                    required
                                    placeholder="Narration / Description"
                                    value={description}
                                    onChange={(e) => setDescription(e.target.value)}
                                    className="input md:col-span-2"
                                />
                            </div>
                            <div className="space-y-2">
                                {lines.map((line, idx) => (
                                    <div key={idx} className="grid grid-cols-1 md:grid-cols-6 gap-2">
                                        <select
                                            required
                                            value={line.account_id}
                                            onChange={(e) => {
                                                const copy = [...lines];
                                                copy[idx].account_id = e.target.value;
                                                setLines(copy);
                                            }}
                                            className="select select--sm md:col-span-2"
                                        >
                                            <option value="">Select Account</option>
                                            {accounts.map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    {a.code} — {a.name}
                                                </option>
                                            ))}
                                        </select>
                                        <input
                                            placeholder="Line Memo"
                                            value={line.description}
                                            onChange={(e) => {
                                                const copy = [...lines];
                                                copy[idx].description = e.target.value;
                                                setLines(copy);
                                            }}
                                            className="input input--sm md:col-span-2"
                                        />
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="Debit"
                                            value={line.debit_npr}
                                            onChange={(e) => {
                                                const copy = [...lines];
                                                copy[idx].debit_npr = e.target.value;
                                                setLines(copy);
                                            }}
                                            className="input input--sm text-right font-mono"
                                        />
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="Credit"
                                            value={line.credit_npr}
                                            onChange={(e) => {
                                                const copy = [...lines];
                                                copy[idx].credit_npr = e.target.value;
                                                setLines(copy);
                                            }}
                                            className="input input--sm text-right font-mono"
                                        />
                                    </div>
                                ))}
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                                <button
                                    type="button"
                                    onClick={() =>
                                        setLines([...lines, { account_id: '', description: '', debit_npr: '0', credit_npr: '0' }])
                                    }
                                    className="linkbtn text-[13px]"
                                >
                                    + Add Line
                                </button>
                                <div className="flex gap-2">
                                    <button type="submit" className="btn btn--sm">
                                        Save Draft
                                    </button>
                                    {canPost && (
                                        <button
                                            type="button"
                                            onClick={(e) => submitEntry(e as unknown as React.FormEvent, true)}
                                            className="btn btn--sm btn--primary"
                                        >
                                            Save & Post
                                        </button>
                                    )}
                                </div>
                            </div>
                        </form>
                    )}

                    <div className="space-y-4">
                        {entries.map((entry) => (
                            <section key={entry.id} className="card card--flush">
                                <div className="card__head">
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-mono text-[13px] font-bold" style={{ color: 'var(--ink)' }}>
                                                {entry.entry_number}
                                            </span>
                                            <span style={{ color: 'var(--muted)' }}>•</span>
                                            <span className="text-[12.5px] font-medium" style={{ color: 'var(--muted)' }}>
                                                {entry.entry_date} ({entry.bs_date} BS)
                                            </span>
                                        </div>
                                        <p>{entry.description}</p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <AttachmentCell
                                            entityType="journal_entry"
                                            entityId={entry.id}
                                            attachments={entry.attachments}
                                            canUpload={canCreate}
                                            onUploaded={load}
                                        />
                                        <span
                                            className={`pill uppercase ${
                                                entry.status === 'posted'
                                                    ? 'pill--good'
                                                    : entry.status === 'reversed'
                                                      ? 'pill--bad'
                                                      : 'pill--warn'
                                            }`}
                                        >
                                            {entry.status}
                                        </span>
                                        {entry.status === 'draft' && canPost && (
                                            <button type="button" onClick={() => postDraft(entry.id)} className="btn btn--sm btn--primary">
                                                Post
                                            </button>
                                        )}
                                        {entry.status === 'posted' && canReverse && (
                                            <button type="button" onClick={() => reverseEntry(entry.id)} className="btn btn--sm btn--danger">
                                                Reverse
                                            </button>
                                        )}
                                    </div>
                                </div>
                                <div className="table-wrap">
                                    <table className="table">
                                        <tbody>
                                            {entry.lines.map((l, i) => (
                                                <tr key={i}>
                                                    <td className="font-mono text-xs">
                                                        {l.account?.code} — {l.account?.name}
                                                    </td>
                                                    <td className="muted">{l.description}</td>
                                                    <td className="r font-mono w-36">
                                                        {Number(l.debit_npr) > 0 ? formatMoney(l.debit_npr) : '—'}
                                                    </td>
                                                    <td className="r font-mono w-36">
                                                        {Number(l.credit_npr) > 0 ? formatMoney(l.credit_npr) : '—'}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        ))}
                    </div>
                </>
            ) : (
                <section className="card card--flush">
                    <div className="toolbar justify-between">
                        <select
                            value={ledgerAccountId}
                            onChange={(e) => setLedgerAccountId(e.target.value)}
                            className="select max-w-md w-full"
                        >
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.code} — {a.name}
                                </option>
                            ))}
                        </select>
                        {ledgerData && (
                            <div className="text-[13.5px] font-mono font-bold" style={{ color: 'var(--ink)' }}>
                                Closing Balance: {formatMoney(ledgerData.closing_balance_npr)}
                            </div>
                        )}
                    </div>
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th>Entry #</th>
                                    <th>Description</th>
                                    <th className="r hide-sm">Debit</th>
                                    <th className="r hide-sm">Credit</th>
                                    <th className="r">Balance</th>
                                </tr>
                            </thead>
                            <tbody>
                                {ledgerData?.entries.map((row) => (
                                    <tr key={row.id}>
                                        <td className="muted hide-sm">
                                            {row.entry_date} ({row.bs_date})
                                        </td>
                                        <td className="m-main font-mono">{row.entry_number}</td>
                                        <td className="m-sub">{row.description}</td>
                                        <td className="r muted hide-sm font-mono">{formatMoney(row.debit_npr, '')}</td>
                                        <td className="r muted hide-sm font-mono">{formatMoney(row.credit_npr, '')}</td>
                                        <td className="r m-end bold font-mono">{formatMoney(row.running_balance_npr, '')}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
        </div>
    );
}
