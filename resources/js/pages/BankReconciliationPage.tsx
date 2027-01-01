import React, { useEffect, useState } from 'react';
import { AlertTriangle, CheckCircle2, Link2, Plus, Sparkles, Trash2, Upload } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, BankAccount, BankStatementLineRow, BankStatementRow } from '../types';

interface NewStmtLine {
    transaction_date: string;
    reference_no: string;
    description: string;
    debit_amount: string;
    credit_amount: string;
    running_balance: string;
}

interface UnmatchedBookLine {
    id: number;
    entry_number: string;
    entry_date: string;
    bs_date: string;
    description: string;
    debit_npr: string;
    credit_npr: string;
}

interface BrsDetailPayload {
    statement: BankStatementRow;
    brs: {
        as_of_date: string;
        as_of_bs_date: string;
        bank_closing_balance_npr: string;
        deposits_in_transit_npr: string;
        unpresented_cheques_npr: string;
        adjusted_bank_balance_npr: string;
        book_balance_npr: string;
        unmatched_statement_credits_npr: string;
        unmatched_statement_debits_npr: string;
        adjusted_book_balance_npr: string;
        difference_npr: string;
        is_balanced: boolean;
        unmatched_statement_lines_count: number;
        unexplained_bank_credits_count: number;
        ird_unexplained_credit_alert: boolean;
        deposits_in_transit: { id: number; entry_number: string; entry_date: string; bs_date: string; description: string; amount_npr: string }[];
        unpresented_cheques: { id: number; entry_number: string; entry_date: string; bs_date: string; description: string; amount_npr: string }[];
    };
    unmatched_book_lines: UnmatchedBookLine[];
}

const todayIso = () => new Date().toISOString().slice(0, 10);

export function BankReconciliationPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('reconciliation.manage');

    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [statements, setStatements] = useState<BankStatementRow[]>([]);
    const [selectedDetail, setSelectedDetail] = useState<BrsDetailPayload | null>(null);

    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // New statement form
    const [bankId, setBankId] = useState('');
    const [fromDate, setFromDate] = useState(todayIso());
    const [toDate, setToDate] = useState(todayIso());
    const [openingBal, setOpeningBal] = useState('0');
    const [closingBal, setClosingBal] = useState('0');
    const [autoMatchOnCreate, setAutoMatchOnCreate] = useState(true);
    const [lines, setLines] = useState<NewStmtLine[]>([
        { transaction_date: todayIso(), reference_no: '', description: '', debit_amount: '0', credit_amount: '0', running_balance: '' },
    ]);

    // Match / Adjustment state per line
    const [manualMatchChoice, setManualMatchChoice] = useState<Record<number, string>>({});
    const [adjustLine, setAdjustLine] = useState<BankStatementLineRow | null>(null);
    const [adjAccountId, setAdjAccountId] = useState('');
    const [adjExplanation, setAdjExplanation] = useState('');

    const loadAll = () => {
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => {
            const nonCash = r.data.filter((b) => !b.is_cash && b.is_active);
            setBanks(nonCash);
            if (!bankId && nonCash[0]) setBankId(String(nonCash[0].id));
        });
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            const postable = r.data.filter((a) => a.sub_type !== 'header' && a.is_active);
            setAccounts(postable);
            const bankCharges = postable.find((a) => a.code === '5250') ?? postable.find((a) => a.type === 'expense');
            if (bankCharges && !adjAccountId) setAdjAccountId(String(bankCharges.id));
        });
        apiRequest<{ data: BankStatementRow[] }>('/bank-statements').then((r) => {
            setStatements(r.data);
            if (selectedDetail) {
                loadDetail(selectedDetail.statement.id);
            } else if (r.data[0]) {
                loadDetail(r.data[0].id);
            }
        });
    };

    const loadDetail = (id: number) => {
        apiRequest<{ data: BrsDetailPayload }>(`/bank-statements/${id}`)
            .then((r) => setSelectedDetail(r.data))
            .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load BRS detail.'));
    };

    useEffect(() => {
        loadAll();
    }, []);

    const handleCsvUpload = (file: File | undefined) => {
        if (!file) return;
        const reader = new FileReader();
        reader.onload = () => {
            const text = String(reader.result ?? '');
            const rows = text
                .split(/\r?\n/)
                .map((r) => r.trim())
                .filter(Boolean);
            if (rows.length < 2) {
                setError('CSV must have a header row and at least 1 transaction row (date,description,reference,debit,credit,balance).');
                return;
            }
            const parsed: NewStmtLine[] = [];
            for (let i = 1; i < rows.length; i += 1) {
                const cols = rows[i].split(',').map((c) => c.trim().replace(/^"|"$/g, ''));
                if (cols.length < 5) continue;
                parsed.push({
                    transaction_date: cols[0] || todayIso(),
                    description: cols[1] || `Statement Line ${i}`,
                    reference_no: cols[2] || '',
                    debit_amount: cols[3] || '0',
                    credit_amount: cols[4] || '0',
                    running_balance: cols[5] || '',
                });
            }
            if (parsed.length === 0) {
                setError('No valid transaction rows parsed from CSV.');
                return;
            }
            setLines(parsed);
            setFromDate(parsed[0].transaction_date);
            setToDate(parsed[parsed.length - 1].transaction_date);
            if (parsed[parsed.length - 1].running_balance) {
                setClosingBal(parsed[parsed.length - 1].running_balance);
            }
            setNotice(`Parsed ${parsed.length} bank statement line(s) from CSV.`);
        };
        reader.readAsText(file);
    };

    const submitStatement = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setNotice(null);
        try {
            const res = await apiRequest<{ data: BrsDetailPayload; auto_matched_count: number }>('/bank-statements', {
                method: 'POST',
                body: JSON.stringify({
                    bank_account_id: Number(bankId),
                    from_date: fromDate,
                    to_date: toDate,
                    opening_balance: Number(openingBal),
                    closing_balance: Number(closingBal),
                    auto_match: autoMatchOnCreate,
                    lines: lines.map((l) => ({
                        transaction_date: l.transaction_date,
                        reference_no: l.reference_no || null,
                        description: l.description,
                        debit_amount: Number(l.debit_amount || 0),
                        credit_amount: Number(l.credit_amount || 0),
                        running_balance: l.running_balance ? Number(l.running_balance) : null,
                    })),
                }),
            });
            setSelectedDetail(res.data);
            setNotice(`Statement saved. Auto-matched ${res.auto_matched_count} line(s) with GL.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create bank statement.');
        }
    };

    const runAutoMatch = async (statementId: number) => {
        setError(null);
        setNotice(null);
        try {
            const res = await apiRequest<{ matched_count: number; data: BrsDetailPayload }>(
                `/bank-statements/${statementId}/auto-match`,
                { method: 'POST' }
            );
            setNotice(`Auto-matched ${res.matched_count} additional line(s).`);
            loadDetail(statementId);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Auto-match failed.');
        }
    };

    const matchSingleLine = async (stmtLineId: number) => {
        const glLineId = manualMatchChoice[stmtLineId];
        if (!glLineId || !selectedDetail) return;
        setError(null);
        try {
            await apiRequest(`/bank-statement-lines/${stmtLineId}/match`, {
                method: 'POST',
                body: JSON.stringify({ journal_entry_line_id: Number(glLineId) }),
            });
            loadDetail(selectedDetail.statement.id);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Match failed.');
        }
    };

    const unmatchSingleLine = async (stmtLineId: number) => {
        if (!selectedDetail) return;
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/bank-statement-lines/${stmtLineId}/unmatch`, { method: 'POST' });
            loadDetail(selectedDetail.statement.id);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Unmatch failed.');
        }
    };

    const submitAdjustment = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!adjustLine || !selectedDetail) return;
        setError(null);
        try {
            await apiRequest(`/bank-statement-lines/${adjustLine.id}/adjust`, {
                method: 'POST',
                body: JSON.stringify({
                    counter_account_id: Number(adjAccountId),
                    explanation: adjExplanation,
                }),
            });
            setAdjustLine(null);
            setAdjExplanation('');
            setNotice('Posted adjusting journal entry and matched bank statement line.');
            loadDetail(selectedDetail.statement.id);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Adjustment failed.');
        }
    };

    const finalizeStatement = async (statementId: number) => {
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/bank-statements/${statementId}/finalize`, { method: 'POST' });
            setNotice('Bank Reconciliation Statement finalized cleanly.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Finalization failed.');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Bank Statements & Reconciliation (BRS)"
                subtitle="Match bank statement lines against General Ledger, resolve bank charges, and eliminate unexplained bank credits for IRD Sec 81 audits."
            />

            {error && <div className="alert alert--bad">{error}</div>}
            {notice && <div className="alert alert--good">{notice}</div>}

            {canManage && (
                <form onSubmit={submitStatement} className="card space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="chead mb-0">
                            <h2>Import / Enter Bank Statement</h2>
                            <p>Upload a CSV (`date,description,reference,debit,credit,balance`) or enter statement lines manually.</p>
                        </div>
                        <label className="btn btn--sm cursor-pointer">
                            <Upload className="w-3.5 h-3.5" /> Import CSV
                            <input
                                type="file"
                                accept=".csv,text/csv"
                                className="hidden"
                                onChange={(e) => {
                                    handleCsvUpload(e.target.files?.[0]);
                                    e.target.value = '';
                                }}
                            />
                        </label>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                        <div className="md:col-span-4">
                            <label className="field-label">Bank Account *</label>
                            <select required value={bankId} onChange={(e) => setBankId(e.target.value)} className="select w-full">
                                <option value="">Select Bank Account</option>
                                {banks.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.account_name} ({b.currency_code})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label">Statement From Date (BS / AD) *</label>
                            <DualDateInput required value={fromDate} onChange={setFromDate} ariaLabel="Statement from date" />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label">Statement To Date (BS / AD) *</label>
                            <DualDateInput required value={toDate} onChange={setToDate} ariaLabel="Statement to date" />
                        </div>
                        <div className="md:col-span-6">
                            <label className="field-label">Opening Balance (NPR) *</label>
                            <input
                                required
                                type="number"
                                step="0.01"
                                placeholder="0.00"
                                value={openingBal}
                                onChange={(e) => setOpeningBal(e.target.value)}
                                className="input text-right font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-6">
                            <label className="field-label">Closing Balance (NPR) *</label>
                            <input
                                required
                                type="number"
                                step="0.01"
                                placeholder="0.00"
                                value={closingBal}
                                onChange={(e) => setClosingBal(e.target.value)}
                                className="input text-right font-mono w-full"
                            />
                        </div>
                    </div>

                    <div className="space-y-2.5">
                        {lines.map((line, idx) => (
                            <div
                                key={idx}
                                className="p-3 rounded-xl grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end"
                                style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}
                            >
                                <div className="md:col-span-3">
                                    <label className="field-label--sub">Txn Date (BS / AD)</label>
                                    <DualDateInput
                                        size="sm"
                                        value={line.transaction_date}
                                        onChange={(val) => {
                                            const copy = [...lines];
                                            copy[idx].transaction_date = val;
                                            setLines(copy);
                                        }}
                                        ariaLabel={`Line ${idx + 1} date`}
                                    />
                                </div>
                                <div className="md:col-span-3">
                                    <label className="field-label--sub">Narration / Particulars *</label>
                                    <input
                                        required
                                        placeholder="e.g. ConnectIPS Transfer or Bank Fee"
                                        value={line.description}
                                        onChange={(e) => {
                                            const copy = [...lines];
                                            copy[idx].description = e.target.value;
                                            setLines(copy);
                                        }}
                                        className="input input--sm w-full"
                                    />
                                </div>
                                <div className="md:col-span-2">
                                    <label className="field-label--sub">Cheque / Ref #</label>
                                    <input
                                        placeholder="e.g. REF-102"
                                        value={line.reference_no}
                                        onChange={(e) => {
                                            const copy = [...lines];
                                            copy[idx].reference_no = e.target.value;
                                            setLines(copy);
                                        }}
                                        className="input input--sm font-mono w-full"
                                    />
                                </div>
                                <div className="md:col-span-1">
                                    <label className="field-label--sub">Debit (Out)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={line.debit_amount}
                                        onChange={(e) => {
                                            const copy = [...lines];
                                            copy[idx].debit_amount = e.target.value;
                                            setLines(copy);
                                        }}
                                        className="input input--sm text-right font-mono w-full"
                                    />
                                </div>
                                <div className="md:col-span-1">
                                    <label className="field-label--sub">Credit (In)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={line.credit_amount}
                                        onChange={(e) => {
                                            const copy = [...lines];
                                            copy[idx].credit_amount = e.target.value;
                                            setLines(copy);
                                        }}
                                        className="input input--sm text-right font-mono w-full"
                                    />
                                </div>
                                <div className="md:col-span-2 flex items-end gap-1">
                                    <div className="flex-1">
                                        <label className="field-label--sub">Running Balance</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            placeholder="0.00"
                                            value={line.running_balance}
                                            onChange={(e) => {
                                                const copy = [...lines];
                                                copy[idx].running_balance = e.target.value;
                                                setLines(copy);
                                            }}
                                            className="input input--sm text-right font-mono w-full"
                                        />
                                    </div>
                                    {lines.length > 1 && (
                                        <button
                                            type="button"
                                            onClick={() => setLines(lines.filter((_, i) => i !== idx))}
                                            className="btn btn--sm btn--ghost text-rose-600"
                                            title="Remove line"
                                        >
                                            <Trash2 className="w-3.5 h-3.5" />
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <button
                                type="button"
                                onClick={() =>
                                    setLines([
                                        ...lines,
                                        {
                                            transaction_date: toDate,
                                            reference_no: '',
                                            description: '',
                                            debit_amount: '0',
                                            credit_amount: '0',
                                            running_balance: '',
                                        },
                                    ])
                                }
                                className="btn btn--sm btn--ghost"
                            >
                                <Plus className="w-3.5 h-3.5" /> Add Statement Line
                            </button>
                            <label className="inline-flex items-center gap-2 text-xs font-medium">
                                <input
                                    type="checkbox"
                                    checked={autoMatchOnCreate}
                                    onChange={(e) => setAutoMatchOnCreate(e.target.checked)}
                                />
                                Auto-match lines against GL on save
                            </label>
                        </div>
                    </div>

                    <button type="submit" className="btn btn--primary">
                        Save Bank Statement &amp; Run BRS
                    </button>
                </form>
            )}

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>Saved Bank Statements (Sec 81 Archive)</h2>
                        <p>Select a statement to open the Bank Reconciliation Statement &amp; line-matching workspace.</p>
                    </div>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Statement #</th>
                                <th>Bank Account</th>
                                <th className="hide-sm">Period (AD / BS)</th>
                                <th className="r">Opening</th>
                                <th className="r">Closing</th>
                                <th>Status</th>
                                <th>PDF / CSV</th>
                                <th className="r">Open</th>
                            </tr>
                        </thead>
                        <tbody>
                            {statements.map((st) => (
                                <tr key={st.id}>
                                    <td className="m-main font-mono font-semibold">{st.statement_number}</td>
                                    <td>{st.bank_account?.account_name}</td>
                                    <td className="hide-sm muted">
                                        {st.from_date} → {st.to_date} ({st.from_bs_date} → {st.to_bs_date})
                                    </td>
                                    <td className="r font-mono">{formatMoney(st.opening_balance)}</td>
                                    <td className="r m-end bold font-mono">{formatMoney(st.closing_balance)}</td>
                                    <td className="m-tag">
                                        <span className={st.status === 'reconciled' ? 'pill pill--good' : 'pill pill--warn'}>
                                            {st.status}
                                        </span>
                                    </td>
                                    <td>
                                        <AttachmentCell
                                            entityType="bank_statement"
                                            entityId={st.id}
                                            attachments={st.attachments}
                                            canUpload={canManage}
                                            onUploaded={loadAll}
                                        />
                                    </td>
                                    <td className="r m-act">
                                        <button type="button" onClick={() => loadDetail(st.id)} className="btn btn--sm">
                                            Inspect BRS
                                        </button>
                                    </td>
                                </tr>
                            ))}
                            {statements.length === 0 && (
                                <tr>
                                    <td colSpan={8} className="text-center py-6 muted">
                                        No bank statements uploaded yet.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            {selectedDetail && (
                <div className="space-y-4">
                    {selectedDetail.brs.ird_unexplained_credit_alert && (
                        <div className="alert alert--bad flex items-center gap-2">
                            <AlertTriangle className="w-4 h-4 shrink-0" />
                            <span>
                                <strong>IRD Audit Risk — Unexplained Bank Credits:</strong>{' '}
                                {selectedDetail.brs.unexplained_bank_credits_count} bank deposit(s) totaling{' '}
                                <strong className="font-mono">
                                    {formatMoney(selectedDetail.brs.unmatched_statement_credits_npr)}
                                </strong>{' '}
                                are unmatched in GL. Unexplained credits can be taxed as concealed income during an IRD audit.
                            </span>
                        </div>
                    )}

                    <div className="card space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="chead mb-0">
                                <h2>
                                    BRS Summary — {selectedDetail.statement.statement_number} (
                                    {selectedDetail.statement.bank_account?.account_name})
                                </h2>
                                <p>
                                    As of {selectedDetail.brs.as_of_date} ({selectedDetail.brs.as_of_bs_date} BS)
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {selectedDetail.statement.status !== 'reconciled' && canManage && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={() => runAutoMatch(selectedDetail.statement.id)}
                                            className="btn btn--sm"
                                        >
                                            <Sparkles className="w-3.5 h-3.5" /> Auto-Match
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => finalizeStatement(selectedDetail.statement.id)}
                                            className="btn btn--sm btn--primary"
                                        >
                                            <CheckCircle2 className="w-3.5 h-3.5" /> Finalize BRS
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                            <div className="p-3 rounded-xl space-y-1.5" style={{ background: 'var(--card-2)' }}>
                                <div className="font-semibold">Bank Statement Side</div>
                                <div className="flex justify-between">
                                    <span>Closing Balance per Bank Statement</span>
                                    <span className="font-mono">{formatMoney(selectedDetail.brs.bank_closing_balance_npr)}</span>
                                </div>
                                <div className="flex justify-between text-emerald-700">
                                    <span>Add: Deposits in Transit (GL not in Bank)</span>
                                    <span className="font-mono">+ {formatMoney(selectedDetail.brs.deposits_in_transit_npr)}</span>
                                </div>
                                <div className="flex justify-between text-rose-700">
                                    <span>Less: Unpresented Cheques (GL not cleared)</span>
                                    <span className="font-mono">- {formatMoney(selectedDetail.brs.unpresented_cheques_npr)}</span>
                                </div>
                                <div className="flex justify-between font-bold border-t pt-1.5" style={{ borderColor: 'var(--line)' }}>
                                    <span>Adjusted Bank Balance</span>
                                    <span className="font-mono">{formatMoney(selectedDetail.brs.adjusted_bank_balance_npr)}</span>
                                </div>
                            </div>

                            <div className="p-3 rounded-xl space-y-1.5" style={{ background: 'var(--card-2)' }}>
                                <div className="font-semibold">General Ledger (Book) Side</div>
                                <div className="flex justify-between">
                                    <span>Book Balance per GL</span>
                                    <span className="font-mono">{formatMoney(selectedDetail.brs.book_balance_npr)}</span>
                                </div>
                                <div className="flex justify-between text-emerald-700">
                                    <span>Add: Unmatched Bank Credits</span>
                                    <span className="font-mono">+ {formatMoney(selectedDetail.brs.unmatched_statement_credits_npr)}</span>
                                </div>
                                <div className="flex justify-between text-rose-700">
                                    <span>Less: Unmatched Bank Debits / Charges</span>
                                    <span className="font-mono">- {formatMoney(selectedDetail.brs.unmatched_statement_debits_npr)}</span>
                                </div>
                                <div className="flex justify-between font-bold border-t pt-1.5" style={{ borderColor: 'var(--line)' }}>
                                    <span>Adjusted Book Balance</span>
                                    <span className="font-mono">{formatMoney(selectedDetail.brs.adjusted_book_balance_npr)}</span>
                                </div>
                            </div>
                        </div>

                        <div className="flex items-center justify-between text-sm font-semibold">
                            <span>Reconciliation Difference</span>
                            <span className={`pill font-mono ${selectedDetail.brs.is_balanced ? 'pill--good' : 'pill--warn'}`}>
                                {selectedDetail.brs.is_balanced
                                    ? 'Balanced (0.00)'
                                    : `Diff: ${formatMoney(selectedDetail.brs.difference_npr)}`}
                            </span>
                        </div>
                    </div>

                    {adjustLine && (
                        <form onSubmit={submitAdjustment} className="card space-y-3" style={{ borderColor: 'var(--accent)' }}>
                            <div className="flex items-center justify-between">
                                <div className="chead mb-0">
                                    <h2>Post Bank Adjustment Journal — Line #{adjustLine.line_number}</h2>
                                    <p>
                                        {adjustLine.transaction_date} · {adjustLine.description} ·{' '}
                                        {Number(adjustLine.credit_amount) > 0
                                            ? `Deposit ${formatMoney(adjustLine.credit_amount)}`
                                            : `Withdrawal ${formatMoney(adjustLine.debit_amount)}`}
                                    </p>
                                </div>
                                <button type="button" onClick={() => setAdjustLine(null)} className="btn btn--sm btn--ghost">
                                    Cancel
                                </button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
                                <div>
                                    <label className="field-label">Counterpart Ledger Account *</label>
                                    <select
                                        required
                                        value={adjAccountId}
                                        onChange={(e) => setAdjAccountId(e.target.value)}
                                        className="select w-full"
                                    >
                                        <option value="">Select Account (e.g. 5250 Bank Charges)</option>
                                        {accounts.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.code} — {a.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="md:col-span-2">
                                    <label className="field-label">IRD Explanation / Source Note *</label>
                                    <input
                                        required
                                        placeholder="e.g. Monthly bank service charge or interest credit"
                                        value={adjExplanation}
                                        onChange={(e) => setAdjExplanation(e.target.value)}
                                        className="input w-full"
                                    />
                                </div>
                            </div>
                            <button type="submit" className="btn btn--primary">
                                Post Journal &amp; Match Line
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Bank Statement Lines</h2>
                                <p>Match each line with an unmatched GL entry or post an adjusting entry.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Date (AD / BS)</th>
                                        <th>Description &amp; Ref</th>
                                        <th className="r">Debit (Out)</th>
                                        <th className="r">Credit (In)</th>
                                        <th>Match Status</th>
                                        <th className="r">Reconcile Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {selectedDetail.statement.lines.map((line) => (
                                        <tr key={line.id}>
                                            <td className="font-mono">{line.line_number}</td>
                                            <td className="muted">
                                                {line.transaction_date} ({line.bs_date})
                                            </td>
                                            <td className="m-main">
                                                <div className="font-medium">{line.description}</div>
                                                <div className="text-xs text-[var(--muted)]">
                                                    {line.reference_no ? `Ref: ${line.reference_no} · ` : ''}
                                                    {line.matched_journal_line?.journal_entry
                                                        ? `GL: ${line.matched_journal_line.journal_entry.entry_number}`
                                                        : line.explanation ?? ''}
                                                </div>
                                            </td>
                                            <td className="r font-mono">
                                                {Number(line.debit_amount) > 0 ? formatMoney(line.debit_amount) : '—'}
                                            </td>
                                            <td className="r font-mono">
                                                {Number(line.credit_amount) > 0 ? formatMoney(line.credit_amount) : '—'}
                                            </td>
                                            <td className="m-tag">
                                                <span
                                                    className={
                                                        line.match_status === 'matched' || line.match_status === 'adjusted'
                                                            ? 'pill pill--good'
                                                            : 'pill pill--warn'
                                                    }
                                                >
                                                    {line.match_status}
                                                </span>
                                            </td>
                                            <td className="r m-act">
                                                {selectedDetail.statement.status !== 'reconciled' && canManage && (
                                                    <>
                                                        {line.match_status === 'unmatched' ? (
                                                            <div className="inline-flex flex-wrap items-center justify-end gap-1">
                                                                <select
                                                                    value={manualMatchChoice[line.id] ?? ''}
                                                                    onChange={(e) =>
                                                                        setManualMatchChoice({
                                                                            ...manualMatchChoice,
                                                                            [line.id]: e.target.value,
                                                                        })
                                                                    }
                                                                    className="select select--sm max-w-[190px]"
                                                                >
                                                                    <option value="">Match GL entry…</option>
                                                                    {selectedDetail.unmatched_book_lines.map((gl) => (
                                                                        <option key={gl.id} value={gl.id}>
                                                                            {gl.entry_number} ·{' '}
                                                                            {Number(gl.debit_npr) > 0
                                                                                ? `+${formatMoney(gl.debit_npr)}`
                                                                                : `-${formatMoney(gl.credit_npr)}`}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                                {manualMatchChoice[line.id] && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => matchSingleLine(line.id)}
                                                                        className="btn btn--sm btn--primary"
                                                                    >
                                                                        <Link2 className="w-3 h-3" /> Link
                                                                    </button>
                                                                )}
                                                                <button
                                                                    type="button"
                                                                    onClick={() => {
                                                                        setAdjustLine(line);
                                                                        setAdjExplanation(line.description);
                                                                    }}
                                                                    className="btn btn--sm"
                                                                >
                                                                    Adjust JE
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <button
                                                                type="button"
                                                                onClick={() => unmatchSingleLine(line.id)}
                                                                className="btn btn--sm btn--ghost"
                                                            >
                                                                {line.match_status === 'adjusted' ? 'Undo JE' : 'Unmatch'}
                                                            </button>
                                                        )}
                                                    </>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}
        </div>
    );
}
