import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowLeftRight,
    FileText,
    Plus,
    Receipt,
    Search,
    ShoppingBag,
    UserCheck,
    Wallet,
    X,
} from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { animateDrawerClose, animateDrawerOpen } from '../lib/motion';
import { Account, AttachmentRecord } from '../types';

type JournalCategory = 'sales' | 'purchase' | 'payment' | 'claim' | 'manual' | 'other';

interface JournalLine {
    id?: number;
    line_number?: number;
    account_id: number;
    account?: { id: number; code: string; name: string; type?: string };
    client?: { id: number; name: string } | null;
    vendor?: { id: number; name: string } | null;
    description: string;
    debit_npr: string;
    credit_npr: string;
    currency_code?: string | null;
    fx_debit?: string | null;
    fx_credit?: string | null;
    exchange_rate?: string | null;
}

interface SourceSummary {
    category: JournalCategory;
    source_label: string;
    doc_number: string | null;
    party_name: string | null;
    party_pan: string | null;
    item_titles: string[];
    items_preview: string | null;
}

interface LinkedEntryRef {
    id: number;
    entry_number: string;
    entry_date: string;
    bs_date: string;
    description: string;
    status: string;
}

interface SourceDetailSales {
    kind: 'sales_invoice';
    doc_number: string;
    date_ad: string | null;
    bs_date: string;
    due_date: string | null;
    supply_type: string;
    currency_code: string;
    exchange_rate: string;
    status: string;
    payment_status: string;
    notes: string | null;
    party: {
        name: string;
        pan_number: string | null;
        type: string;
        email: string | null;
        phone: string | null;
        location: string;
    } | null;
    totals: {
        subtotal: string;
        discount_total: string;
        taxable_amount: string;
        zero_rated_amount: string;
        exempt_amount: string;
        vat_amount: string;
        grand_total: string;
        base_grand_total: string;
        paid_amount: string;
        credited_amount: string;
    };
    items: Array<{
        id: number;
        description: string;
        quantity: string;
        unit: string | null;
        unit_price: string;
        discount_amount: string;
        tax_name: string | null;
        tax_rate: string | null;
        line_subtotal: string;
        tax_amount: string;
        line_total: string;
        base_line_total: string;
        account: string | null;
    }>;
}

interface SourceDetailPurchase {
    kind: 'purchase_invoice';
    doc_number: string;
    vendor_invoice_number: string | null;
    date_ad: string | null;
    bs_date: string;
    due_date: string | null;
    purchase_type: string;
    is_reverse_charge: boolean;
    customs_declaration_no: string | null;
    currency_code: string;
    exchange_rate: string;
    status: string;
    payment_status: string;
    notes: string | null;
    tds_category: { code: string; name: string; section_ref: string } | null;
    party: { name: string; pan_number: string | null; type: string } | null;
    totals: {
        taxable_amount: string;
        exempt_amount: string;
        input_vat_total: string;
        claimable_vat_amount: string;
        non_claimable_vat_amount: string;
        reverse_charge_vat_amount: string;
        tds_rate_snapshot: string | null;
        tds_amount: string;
        grand_total: string;
        net_payable_amount: string;
        base_net_payable_amount: string;
        paid_amount: string;
    };
    items: Array<{
        id: number;
        description: string;
        quantity: string;
        unit: string | null;
        unit_price: string;
        tax_name: string | null;
        tax_rate: string | null;
        vat_claimability: string;
        claimable_ratio: string | null;
        line_subtotal: string;
        tax_amount: string;
        claimable_vat_amount: string;
        non_claimable_vat_amount: string;
        line_total: string;
        base_line_total: string;
        account: string | null;
    }>;
}

interface SourceDetailClaim {
    kind: 'expense_claim';
    doc_number: string;
    claim_type: string;
    title: string;
    claimant_name: string;
    claimant_pan: string | null;
    date_ad: string | null;
    bs_date: string;
    director_fund_source: string | null;
    director_payment_ref: string | null;
    status: string;
    notes: string | null;
    totals: {
        taxable_amount_npr: string;
        exempt_amount_npr: string;
        claimable_vat_amount_npr: string;
        non_claimable_vat_amount_npr: string;
        tds_amount_npr: string;
        gross_amount_npr: string;
        net_reimbursable_npr: string;
        settled_amount_npr: string;
    };
    items: Array<{
        id: number;
        expense_date: string | null;
        bs_date: string | null;
        vendor_name: string | null;
        vendor_pan: string | null;
        vendor_invoice_no: string | null;
        invoice_type: string | null;
        description: string;
        subtotal_npr: string;
        vat_amount_npr: string;
        vat_claimability: string | null;
        claimable_vat_npr: string;
        non_claimable_vat_npr: string;
        tds_amount_npr: string;
        gross_amount_npr: string;
        net_reimbursable_npr: string;
        account: string | null;
    }>;
}

interface SourceDetailPayment {
    kind: 'payment';
    doc_number: string;
    direction: 'receipt' | 'disbursement';
    date_ad: string | null;
    bs_date: string;
    payment_method: string | null;
    reference_no: string | null;
    currency_code: string;
    exchange_rate: string;
    status: string;
    notes: string | null;
    party: { name: string; pan_number: string | null; role: string } | null;
    bank_account: { name: string; bank_name: string | null; currency_code: string } | null;
    totals: {
        gross_settled_amount: string;
        tds_amount: string;
        net_cash_amount: string;
        base_net_cash_npr: string;
        base_tds_npr: string;
        fx_gain_loss_npr: string;
    };
    allocations: Array<{
        id: number;
        doc_type: string;
        doc_number: string | null;
        cash_allocated_amount: string;
        tds_allocated_amount: string;
        total_settled_amount: string;
        fx_gain_loss_npr: string;
    }>;
}

interface SourceDetailNote {
    kind: 'credit_note' | 'debit_note';
    doc_number: string;
    ref_doc_number: string | null;
    date_ad: string | null;
    bs_date: string;
    reason: string;
    currency_code: string;
    party: { name: string; pan_number: string | null } | null;
    totals: Record<string, string>;
    items: Array<{
        id: number;
        description: string;
        quantity: string;
        unit_price: string;
        line_subtotal: string;
        tax_amount?: string;
        claimable_vat_amount?: string;
        line_total: string;
    }>;
}

type SourceDetail =
    | SourceDetailSales
    | SourceDetailPurchase
    | SourceDetailClaim
    | SourceDetailPayment
    | SourceDetailNote;

interface JournalEntry {
    id: number;
    entry_number: string;
    entry_date: string;
    bs_date: string;
    vat_period: string;
    source_type?: string | null;
    source_id?: number | null;
    description: string;
    status: 'draft' | 'posted' | 'reversed' | string;
    total_debit_npr: string;
    total_credit_npr: string;
    posted_at?: string | null;
    fiscal_year?: { id: number; code: string; name: string } | null;
    fiscal_period?: { id: number; period_code: string; month_name: string } | null;
    creator?: { id: number; name: string; email: string } | null;
    poster?: { id: number; name: string; email: string } | null;
    reverses_entry?: LinkedEntryRef | null;
    reversed_by_entry?: LinkedEntryRef | null;
    lines: JournalLine[];
    attachments?: AttachmentRecord[];
    source_summary?: SourceSummary;
    source_detail?: SourceDetail | null;
    corrected_elsewhere?: string | null;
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

function categoryPillClass(category?: JournalCategory): string {
    switch (category) {
        case 'sales':
            return 'pill--good';
        case 'purchase':
            return 'pill--accent';
        case 'payment':
            return 'pill--info';
        case 'claim':
            return 'pill--warn';
        default:
            return 'pill--plain';
    }
}

function categoryIcon(category?: JournalCategory) {
    switch (category) {
        case 'sales':
            return <Receipt className="w-3.5 h-3.5" />;
        case 'purchase':
            return <ShoppingBag className="w-3.5 h-3.5" />;
        case 'payment':
            return <Wallet className="w-3.5 h-3.5" />;
        case 'claim':
            return <UserCheck className="w-3.5 h-3.5" />;
        default:
            return <FileText className="w-3.5 h-3.5" />;
    }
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

    const [searchQuery, setSearchQuery] = useState('');
    const [loadCount, setLoadCount] = useState(0);
    const [categoryFilter, setCategoryFilter] = useState<'all' | JournalCategory>('all');
    const [composerOpen, setComposerOpen] = useState(false);

    const [selectedEntry, setSelectedEntry] = useState<JournalEntry | null>(null);
    const [detailEntry, setDetailEntry] = useState<JournalEntry | null>(null);
    const [detailLoading, setDetailLoading] = useState(false);

    const drawerRef = useRef<HTMLElement>(null);
    const scrimRef = useRef<HTMLDivElement>(null);

    const [entryDate, setEntryDate] = useState(new Date().toISOString().slice(0, 10));
    const [description, setDescription] = useState('');
    const [lines, setLines] = useState<{ account_id: string; description: string; debit_npr: string; credit_npr: string }[]>([
        { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
        { account_id: '', description: '', debit_npr: '0', credit_npr: '0' },
    ]);

    const [ledgerAccountId, setLedgerAccountId] = useState('');
    const [ledgerData, setLedgerData] = useState<{ opening_balance_npr: string; closing_balance_npr: string; entries: LedgerRow[] } | null>(
        null
    );

    const load = () => {
        apiRequest<{ data: JournalEntry[] }>('/journal-entries').then((r) => {
            setEntries(r.data);
            setLoadCount((count) => count + 1);
        });
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            const postable = r.data.filter((a) => a.sub_type !== 'header');
            setAccounts(postable);
            if (!ledgerAccountId && postable.length > 0) {
                setLedgerAccountId(String(postable[0].id));
            }
        });
    };

    const loadDetail = (id: number) => {
        setDetailLoading(true);
        apiRequest<{ data: JournalEntry }>(`/journal-entries/${id}`)
            .then((r) => setDetailEntry(r.data))
            .catch(() => {})
            .finally(() => setDetailLoading(false));
    };

    useEffect(() => {
        load();
    }, []);

    useEffect(() => {
        const search = searchQuery.trim();
        if (!search) return;
        const timer = setTimeout(() => {
            apiRequest<{ data: JournalEntry[] }>(`/journal-entries?search=${encodeURIComponent(search)}`)
                .then((r) =>
                    setEntries((loaded) => {
                        const loadedIds = new Set(loaded.map((e) => e.id));
                        const older = r.data.filter((e) => !loadedIds.has(e.id));
                        return [...loaded, ...older].sort((a, b) => b.entry_date.localeCompare(a.entry_date) || b.id - a.id);
                    })
                )
                .catch(() => {});
        }, 300);
        return () => clearTimeout(timer);
    }, [searchQuery, loadCount]);

    useEffect(() => {
        if (tab === 'ledger' && ledgerAccountId) {
            apiRequest<{ opening_balance_npr: string; closing_balance_npr: string; entries: LedgerRow[] }>(
                `/general-ledger?account_id=${ledgerAccountId}`
            ).then(setLedgerData);
        }
    }, [tab, ledgerAccountId]);

    useEffect(() => {
        if (selectedEntry) {
            animateDrawerOpen(drawerRef.current, scrimRef.current);
        }
    }, [selectedEntry?.id]);

    useEffect(() => {
        if (!selectedEntry) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') closeDrawer();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [selectedEntry]);

    const openDrawer = (entry: JournalEntry) => {
        setError(null);
        setSelectedEntry(entry);
        setDetailEntry(entry);
        loadDetail(entry.id);
    };

    const switchDrawerEntry = (id: number) => {
        setError(null);
        const existing = entries.find((e) => e.id === id);
        if (existing) {
            setSelectedEntry(existing);
            setDetailEntry(existing);
        }
        loadDetail(id);
    };

    const closeDrawer = () => {
        setError(null);
        animateDrawerClose(drawerRef.current, scrimRef.current, () => {
            setSelectedEntry(null);
            setDetailEntry(null);
        });
    };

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
            setComposerOpen(false);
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
            if (selectedEntry?.id === id) {
                loadDetail(id);
            }
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reverse entry');
        }
    };

    const postDraft = async (id: number) => {
        setError(null);
        try {
            await apiRequest(`/journal-entries/${id}/post`, { method: 'POST' });
            load();
            if (selectedEntry?.id === id) {
                loadDetail(id);
            }
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post entry');
        }
    };

    const categoryCounts = useMemo(() => {
        const counts: Record<string, number> = {
            all: entries.length,
            sales: 0,
            purchase: 0,
            payment: 0,
            claim: 0,
            manual: 0,
            other: 0,
        };
        entries.forEach((e) => {
            const cat = e.source_summary?.category ?? 'manual';
            counts[cat] = (counts[cat] ?? 0) + 1;
        });
        return counts;
    }, [entries]);

    const filteredEntries = useMemo(() => {
        return entries.filter((entry) => {
            const cat = entry.source_summary?.category ?? 'manual';
            if (categoryFilter !== 'all') {
                if (categoryFilter === 'other') {
                    if (cat !== 'other' && cat !== 'claim') return false;
                } else if (cat !== categoryFilter) {
                    return false;
                }
            }
            if (searchQuery.trim()) {
                const q = searchQuery.trim().toLowerCase();
                const s = entry.source_summary;
                const haystack = [
                    entry.entry_number,
                    entry.description,
                    entry.bs_date,
                    entry.vat_period,
                    s?.source_label ?? '',
                    s?.doc_number ?? '',
                    s?.party_name ?? '',
                    s?.items_preview ?? '',
                    ...entry.lines.map((l) => `${l.account?.code ?? ''} ${l.account?.name ?? ''} ${l.description ?? ''}`),
                ]
                    .join(' ')
                    .toLowerCase();
                return haystack.includes(q);
            }
            return true;
        });
    }, [entries, categoryFilter, searchQuery]);

    const activeDetail = detailEntry ?? selectedEntry;
    const activeSource = activeDetail?.source_detail ?? null;
    const activeSummary = activeDetail?.source_summary;

    return (
        <div className="space-y-6">
            <PageHeader
                title="Double-Entry Journals & General Ledger"
                subtitle="Immutable posted journals with balanced NPR debits/credits, purchase & sales item context, and full audit inspection."
                actions={
                    canCreate && tab === 'entries' ? (
                        <button
                            type="button"
                            onClick={() => setComposerOpen((v) => !v)}
                            className={`btn btn--sm ${composerOpen ? '' : 'btn--primary'}`}
                        >
                            {composerOpen ? (
                                <>
                                    <X className="w-3.5 h-3.5" /> Close Form
                                </>
                            ) : (
                                <>
                                    <Plus className="w-3.5 h-3.5" /> New Manual Entry
                                </>
                            )}
                        </button>
                    ) : undefined
                }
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
                    {canCreate && composerOpen && (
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
                            <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                                <div className="md:col-span-5">
                                    <label className="field-label">Entry Date (BS / AD) *</label>
                                    <DualDateInput
                                        required
                                        value={entryDate}
                                        onChange={setEntryDate}
                                        ariaLabel="Journal entry date"
                                    />
                                </div>
                                <div className="md:col-span-7">
                                    <label className="field-label">Narration / Entry Title *</label>
                                    <input
                                        required
                                        placeholder="e.g. Client advance received for domain registration"
                                        value={description}
                                        onChange={(e) => setDescription(e.target.value)}
                                        className="input w-full"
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
                                        <div className="md:col-span-4">
                                            <label className="field-label--sub">Ledger Account *</label>
                                            <select
                                                required
                                                value={line.account_id}
                                                onChange={(e) => {
                                                    const copy = [...lines];
                                                    copy[idx].account_id = e.target.value;
                                                    setLines(copy);
                                                }}
                                                className="select select--sm w-full"
                                            >
                                                <option value="">Select Account</option>
                                                {accounts.map((a) => (
                                                    <option key={a.id} value={a.id}>
                                                        {a.code} — {a.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="md:col-span-4">
                                            <label className="field-label--sub">Line Memo</label>
                                            <input
                                                placeholder="e.g. Advance held pending VAT invoice"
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
                                            <label className="field-label--sub">Debit (NPR)</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="0.00"
                                                value={line.debit_npr}
                                                onChange={(e) => {
                                                    const copy = [...lines];
                                                    copy[idx].debit_npr = e.target.value;
                                                    setLines(copy);
                                                }}
                                                className="input input--sm text-right font-mono w-full"
                                            />
                                        </div>
                                        <div className="md:col-span-2">
                                            <label className="field-label--sub">Credit (NPR)</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="0.00"
                                                value={line.credit_npr}
                                                onChange={(e) => {
                                                    const copy = [...lines];
                                                    copy[idx].credit_npr = e.target.value;
                                                    setLines(copy);
                                                }}
                                                className="input input--sm text-right font-mono w-full"
                                            />
                                        </div>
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

                    <section className="card card--flush">
                        <div className="toolbar">
                            <div className="inwrap w-full max-w-[340px]">
                                <Search />
                                <input
                                    className="input"
                                    placeholder="Search JE #, title, item, party, or account…"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                />
                            </div>
                            <div className="flex items-center gap-2 flex-wrap">
                                {(
                                    [
                                        ['all', 'All', categoryCounts.all],
                                        ['sales', 'Sales', categoryCounts.sales],
                                        ['purchase', 'Purchases', categoryCounts.purchase],
                                        ['claim', 'Claims', categoryCounts.claim],
                                        ['payment', 'Payments', categoryCounts.payment],
                                        ['manual', 'Manual', categoryCounts.manual],
                                    ] as const
                                ).map(([key, label, count]) => (
                                    <button
                                        key={key}
                                        type="button"
                                        onClick={() => setCategoryFilter(key)}
                                        className={`chip ${categoryFilter === key ? 'is-active' : ''}`}
                                    >
                                        <span>{label}</span>
                                        <span className="chip__count">{count}</span>
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Journal Title & Items</th>
                                        <th className="hide-sm">Source / Party</th>
                                        <th className="hide-sm">Date (BS / AD)</th>
                                        <th>Status</th>
                                        <th className="r">Amount (NPR)</th>
                                        <th className="hide-sm">Docs</th>
                                        <th className="r hide-sm">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filteredEntries.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="text-center py-8 muted">
                                                No journal entries match your filter.
                                            </td>
                                        </tr>
                                    ) : (
                                        filteredEntries.map((entry) => {
                                            const summary = entry.source_summary;
                                            const itemPreview = summary?.items_preview;
                                            const partyLine = [summary?.party_name, itemPreview].filter(Boolean).join(' · ');

                                            return (
                                                <tr key={entry.id} className="is-click" onClick={() => openDrawer(entry)}>
                                                    <td className="m-main" style={{ whiteSpace: 'normal', minWidth: 260 }}>
                                                        <div className="flex flex-wrap items-center gap-1.5 mb-0.5">
                                                            <span className="font-mono text-[11.5px] font-bold" style={{ color: 'var(--accent-text)' }}>
                                                                {entry.entry_number}
                                                            </span>
                                                            {summary?.doc_number && (
                                                                <span className="kbd font-mono">{summary.doc_number}</span>
                                                            )}
                                                            <span className="text-[11px] font-medium" style={{ color: 'var(--muted)' }}>
                                                                · {entry.lines.length} lines
                                                            </span>
                                                        </div>
                                                        <div className="text-[13.5px] font-semibold leading-snug" style={{ color: 'var(--ink)' }}>
                                                            {entry.description}
                                                        </div>
                                                        {partyLine && (
                                                            <div className="text-[12px] font-medium mt-0.5 truncate max-w-xl" style={{ color: 'var(--muted)' }}>
                                                                {partyLine}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="m-sub hide-sm">
                                                        <span className={`pill ${categoryPillClass(summary?.category)}`}>
                                                            {summary?.source_label ?? 'Manual Journal'}
                                                        </span>
                                                        {summary?.party_name && (
                                                            <div className="text-[12px] font-medium mt-1" style={{ color: 'var(--muted)' }}>
                                                                {summary.party_name}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="muted hide-sm">
                                                        <div>{entry.bs_date} BS</div>
                                                        <div className="text-[11px] opacity-75">
                                                            {entry.entry_date} · VAT {entry.vat_period}
                                                        </div>
                                                    </td>
                                                    <td className="m-tag">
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
                                                    </td>
                                                    <td className="r m-end bold font-mono">
                                                        {formatMoney(entry.total_debit_npr)}
                                                    </td>
                                                    <td className="hide-sm" onClick={(e) => e.stopPropagation()}>
                                                        <AttachmentCell
                                                            entityType="journal_entry"
                                                            entityId={entry.id}
                                                            attachments={entry.attachments}
                                                            canUpload={canCreate}
                                                            onUploaded={() => {
                                                                load();
                                                                if (selectedEntry?.id === entry.id) loadDetail(entry.id);
                                                            }}
                                                        />
                                                    </td>
                                                    <td className="r hide-sm space-x-1.5" onClick={(e) => e.stopPropagation()}>
                                                        {entry.status === 'draft' && canPost && (
                                                            <button
                                                                type="button"
                                                                onClick={() => postDraft(entry.id)}
                                                                className="btn btn--sm btn--primary"
                                                            >
                                                                Post
                                                            </button>
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() => openDrawer(entry)}
                                                            className="btn btn--sm"
                                                        >
                                                            Inspect
                                                        </button>
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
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

            {/* Slide-Over Journal Inspection Drawer */}
            {selectedEntry && activeDetail && (
                <>
                    <div ref={scrimRef} className="scrim" onClick={closeDrawer} />
                    <aside
                        ref={drawerRef}
                        className="drawer drawer--wide"
                        role="dialog"
                        aria-label={`Journal entry ${activeDetail.entry_number}`}
                    >
                        <div className="drawer__grab" />
                        <div className="px-6 py-4 border-b flex items-start justify-between gap-4" style={{ borderColor: 'var(--line)' }}>
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2 mb-1.5">
                                    <span className={`pill ${categoryPillClass(activeSummary?.category)}`}>
                                        {categoryIcon(activeSummary?.category)}
                                        <span>{activeSummary?.source_label ?? 'Manual Journal'}</span>
                                    </span>
                                    <span className="font-mono text-[12px] font-bold" style={{ color: 'var(--accent-text)' }}>
                                        {activeDetail.entry_number}
                                    </span>
                                    {activeSummary?.doc_number && (
                                        <span className="kbd font-mono">{activeSummary.doc_number}</span>
                                    )}
                                    <span
                                        className={`pill uppercase ${
                                            activeDetail.status === 'posted'
                                                ? 'pill--good'
                                                : activeDetail.status === 'reversed'
                                                  ? 'pill--bad'
                                                  : 'pill--warn'
                                        }`}
                                    >
                                        {activeDetail.status}
                                    </span>
                                </div>
                                <h2 className="drawer__title">{activeDetail.description}</h2>
                            </div>
                            <button type="button" onClick={closeDrawer} className="ibtn ibtn--sm" aria-label="Close details">
                                <X className="w-4 h-4" />
                            </button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-6 space-y-5">
                            {/* Hero & Core Metadata */}
                            <div className="drawer-item card" style={{ background: 'var(--card-2)' }}>
                                <div className="flex flex-wrap items-end justify-between gap-4">
                                    <div>
                                        <div className="section-label">Balanced Journal Total</div>
                                        <div className="hero-fig mt-1">{formatMoney(activeDetail.total_debit_npr)}</div>
                                        <div className="text-[12px] mt-1 font-medium" style={{ color: 'var(--muted)' }}>
                                            Debit {formatMoney(activeDetail.total_debit_npr)} = Credit{' '}
                                            {formatMoney(activeDetail.total_credit_npr)}
                                        </div>
                                    </div>
                                    <div className="text-right text-[12.5px]">
                                        <div className="font-semibold" style={{ color: 'var(--ink)' }}>
                                            {activeDetail.bs_date} BS
                                        </div>
                                        <div style={{ color: 'var(--muted)' }}>{activeDetail.entry_date} AD</div>
                                    </div>
                                </div>

                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-4 pt-3 border-t text-[12.5px]" style={{ borderColor: 'var(--line)' }}>
                                    <div>
                                        <div className="section-label">VAT Period</div>
                                        <div className="font-semibold mt-0.5 font-mono">{activeDetail.vat_period}</div>
                                    </div>
                                    <div>
                                        <div className="section-label">Fiscal Year</div>
                                        <div className="font-semibold mt-0.5">
                                            {activeDetail.fiscal_year?.code ?? activeDetail.fiscal_period?.period_code ?? '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="section-label">Party / Counterparty</div>
                                        <div className="font-semibold mt-0.5 truncate">
                                            {activeSummary?.party_name ?? 'Internal / Multiple'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="section-label">Source Ref</div>
                                        <div className="font-semibold mt-0.5 font-mono">
                                            {activeSummary?.doc_number ?? 'Manual'}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {detailLoading && (
                                <div className="text-[12.5px] font-medium px-1" style={{ color: 'var(--muted)' }}>
                                    Loading linked purchase/sales items & audit trail…
                                </div>
                            )}

                            {/* Source Document & Itemized Details */}
                            {activeSource?.kind === 'sales_invoice' && (
                                <div className="drawer-item space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="section-label">Sales Invoice Details & Sold Items</span>
                                        <span className="pill pill--info uppercase">
                                            {activeSource.supply_type.replace(/_/g, ' ')}
                                        </span>
                                    </div>
                                    <div className="card space-y-3">
                                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[12.5px]">
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Client</div>
                                                <div className="font-semibold">{activeSource.party?.name ?? '—'}</div>
                                                {activeSource.party?.pan_number && (
                                                    <div className="font-mono text-[11px]" style={{ color: 'var(--muted)' }}>
                                                        PAN {activeSource.party.pan_number}
                                                    </div>
                                                )}
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Currency / FX</div>
                                                <div className="font-semibold font-mono">
                                                    {activeSource.currency_code} @ {Number(activeSource.exchange_rate)}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Output VAT</div>
                                                <div className="font-semibold font-mono">
                                                    {formatMoney(activeSource.totals.vat_amount, activeSource.currency_code)}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Payment Status</div>
                                                <div className="font-semibold uppercase">{activeSource.payment_status.replace(/_/g, ' ')}</div>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="card card--flush">
                                        <div className="table-wrap">
                                            <table className="table">
                                                <thead>
                                                    <tr>
                                                        <th>Sold Item / Service</th>
                                                        <th className="r">Qty</th>
                                                        <th className="r">Unit Price</th>
                                                        <th className="r">VAT</th>
                                                        <th className="r">Total</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {activeSource.items.map((item) => (
                                                        <tr key={item.id}>
                                                            <td style={{ whiteSpace: 'normal' }}>
                                                                <div>{item.description}</div>
                                                                {item.account && (
                                                                    <div className="text-[11px] font-mono" style={{ color: 'var(--muted)' }}>
                                                                        {item.account}
                                                                    </div>
                                                                )}
                                                            </td>
                                                            <td className="r muted font-mono">
                                                                {Number(item.quantity)} {item.unit ?? ''}
                                                            </td>
                                                            <td className="r muted font-mono">
                                                                {formatMoney(item.unit_price, activeSource.currency_code)}
                                                            </td>
                                                            <td className="r muted font-mono">
                                                                {formatMoney(item.tax_amount, activeSource.currency_code)}
                                                            </td>
                                                            <td className="r bold font-mono">
                                                                {formatMoney(item.line_total, activeSource.currency_code)}
                                                            </td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {activeSource?.kind === 'purchase_invoice' && (
                                <div className="drawer-item space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="section-label">Purchase Bill Details & Purchased Items</span>
                                        <span className="pill pill--accent uppercase">
                                            {activeSource.purchase_type.replace(/_/g, ' ')}
                                            {activeSource.is_reverse_charge ? ' · RC VAT' : ''}
                                        </span>
                                    </div>
                                    <div className="card space-y-3">
                                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[12.5px]">
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Vendor</div>
                                                <div className="font-semibold">{activeSource.party?.name ?? '—'}</div>
                                                {activeSource.party?.pan_number && (
                                                    <div className="font-mono text-[11px]" style={{ color: 'var(--muted)' }}>
                                                        PAN {activeSource.party.pan_number}
                                                    </div>
                                                )}
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Vendor Inv #</div>
                                                <div className="font-semibold font-mono">{activeSource.vendor_invoice_number ?? '—'}</div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Claimable / Non-Claim VAT</div>
                                                <div className="font-semibold font-mono">
                                                    <span style={{ color: 'var(--good)' }}>
                                                        {formatMoney(activeSource.totals.claimable_vat_amount, activeSource.currency_code)}
                                                    </span>
                                                    {' / '}
                                                    <span style={{ color: 'var(--muted)' }}>
                                                        {formatMoney(activeSource.totals.non_claimable_vat_amount, activeSource.currency_code)}
                                                    </span>
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>TDS / Net Payable</div>
                                                <div className="font-semibold font-mono">
                                                    {formatMoney(activeSource.totals.tds_amount, activeSource.currency_code)} ·{' '}
                                                    {formatMoney(activeSource.totals.net_payable_amount, activeSource.currency_code)}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="card card--flush">
                                        <div className="table-wrap">
                                            <table className="table">
                                                <thead>
                                                    <tr>
                                                        <th>Purchased Item / Expense</th>
                                                        <th className="r">Qty</th>
                                                        <th>VAT Rule</th>
                                                        <th className="r">Claim VAT</th>
                                                        <th className="r">Line Total</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {activeSource.items.map((item) => (
                                                        <tr key={item.id}>
                                                            <td style={{ whiteSpace: 'normal' }}>
                                                                <div>{item.description}</div>
                                                                {item.account && (
                                                                    <div className="text-[11px] font-mono" style={{ color: 'var(--muted)' }}>
                                                                        {item.account}
                                                                    </div>
                                                                )}
                                                            </td>
                                                            <td className="r muted font-mono">
                                                                {Number(item.quantity)} {item.unit ?? ''}
                                                            </td>
                                                            <td>
                                                                <span
                                                                    className={`pill ${
                                                                        item.vat_claimability === 'full'
                                                                            ? 'pill--good'
                                                                            : item.vat_claimability === 'partial'
                                                                              ? 'pill--warn'
                                                                              : 'pill--plain'
                                                                    }`}
                                                                >
                                                                    {item.vat_claimability}
                                                                </span>
                                                            </td>
                                                            <td className="r muted font-mono">
                                                                {formatMoney(item.claimable_vat_amount, activeSource.currency_code)}
                                                            </td>
                                                            <td className="r bold font-mono">
                                                                {formatMoney(item.line_total, activeSource.currency_code)}
                                                            </td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {activeSource?.kind === 'expense_claim' && (
                                <div className="drawer-item space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="section-label">Claim & Purchased Items Breakdown</span>
                                        <span className="pill pill--warn uppercase">
                                            {activeSource.claim_type.replace(/_/g, ' ')}
                                        </span>
                                    </div>
                                    <div className="card space-y-3">
                                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[12.5px]">
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Claimant</div>
                                                <div className="font-semibold">{activeSource.claimant_name}</div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Fund Source / Ref</div>
                                                <div className="font-semibold">
                                                    {activeSource.director_fund_source ?? '—'}
                                                    {activeSource.director_payment_ref ? ` (${activeSource.director_payment_ref})` : ''}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Claimable VAT</div>
                                                <div className="font-semibold font-mono" style={{ color: 'var(--good)' }}>
                                                    {formatMoney(activeSource.totals.claimable_vat_amount_npr)}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Net Reimbursable</div>
                                                <div className="font-semibold font-mono">
                                                    {formatMoney(activeSource.totals.net_reimbursable_npr)}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="card card--flush">
                                        <div className="table-wrap">
                                            <table className="table">
                                                <thead>
                                                    <tr>
                                                        <th>Item / Vendor</th>
                                                        <th>Bill / Date</th>
                                                        <th className="r">Base (NPR)</th>
                                                        <th className="r">Claim VAT</th>
                                                        <th className="r">Gross (NPR)</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {activeSource.items.map((item) => (
                                                        <tr key={item.id}>
                                                            <td style={{ whiteSpace: 'normal' }}>
                                                                <div>{item.description}</div>
                                                                <div className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                                                    {item.vendor_name ?? '—'}
                                                                    {item.vendor_pan ? ` · PAN ${item.vendor_pan}` : ''}
                                                                    {item.account ? ` · ${item.account}` : ''}
                                                                </div>
                                                            </td>
                                                            <td className="muted">
                                                                <div>{item.vendor_invoice_no ?? '—'}</div>
                                                                <div className="text-[11px]">{item.bs_date ?? item.expense_date ?? ''}</div>
                                                            </td>
                                                            <td className="r muted font-mono">{formatMoney(item.subtotal_npr, '')}</td>
                                                            <td className="r muted font-mono">{formatMoney(item.claimable_vat_npr, '')}</td>
                                                            <td className="r bold font-mono">{formatMoney(item.gross_amount_npr)}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {activeSource?.kind === 'payment' && (
                                <div className="drawer-item space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="section-label">Payment & Document Allocations</span>
                                        <span className="pill pill--info uppercase">{activeSource.direction}</span>
                                    </div>
                                    <div className="card">
                                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-[12.5px]">
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>{activeSource.party?.role ?? 'Party'}</div>
                                                <div className="font-semibold">{activeSource.party?.name ?? '—'}</div>
                                                {activeSource.party?.pan_number && (
                                                    <div className="font-mono text-[11px]" style={{ color: 'var(--muted)' }}>
                                                        PAN {activeSource.party.pan_number}
                                                    </div>
                                                )}
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Bank / Cash</div>
                                                <div className="font-semibold">{activeSource.bank_account?.name ?? '—'}</div>
                                                <div className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                                    {activeSource.payment_method ?? ''} {activeSource.reference_no ? `· ${activeSource.reference_no}` : ''}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>Net Cash / TDS</div>
                                                <div className="font-semibold font-mono">
                                                    {formatMoney(activeSource.totals.net_cash_amount, activeSource.currency_code)}
                                                </div>
                                                <div className="text-[11px] font-mono" style={{ color: 'var(--muted)' }}>
                                                    TDS: {formatMoney(activeSource.totals.tds_amount, activeSource.currency_code)}
                                                </div>
                                            </div>
                                            <div>
                                                <div style={{ color: 'var(--muted)' }}>FX Gain / Loss</div>
                                                <div className="font-semibold font-mono">
                                                    {formatMoney(activeSource.totals.fx_gain_loss_npr)}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    {activeSource.allocations.length > 0 && (
                                        <div className="card card--flush">
                                            <div className="table-wrap">
                                                <table className="table">
                                                    <thead>
                                                        <tr>
                                                            <th>Allocated Document</th>
                                                            <th className="r">Cash</th>
                                                            <th className="r">TDS</th>
                                                            <th className="r">Settled</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {activeSource.allocations.map((al) => (
                                                            <tr key={al.id}>
                                                                <td>
                                                                    <span className="font-mono">{al.doc_number ?? '—'}</span>{' '}
                                                                    <span className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                                                        ({al.doc_type})
                                                                    </span>
                                                                </td>
                                                                <td className="r muted font-mono">
                                                                    {formatMoney(al.cash_allocated_amount, activeSource.currency_code)}
                                                                </td>
                                                                <td className="r muted font-mono">
                                                                    {formatMoney(al.tds_allocated_amount, activeSource.currency_code)}
                                                                </td>
                                                                <td className="r bold font-mono">
                                                                    {formatMoney(al.total_settled_amount, activeSource.currency_code)}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {(activeSource?.kind === 'credit_note' || activeSource?.kind === 'debit_note') && (
                                <div className="drawer-item space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="section-label">
                                            {activeSource.kind === 'credit_note' ? 'Credit Note Details' : 'Debit Note Details'}
                                        </span>
                                        {activeSource.ref_doc_number && (
                                            <span className="kbd font-mono">Ref {activeSource.ref_doc_number}</span>
                                        )}
                                    </div>
                                    <div className="card text-[12.5px] space-y-1">
                                        <div>
                                            <span style={{ color: 'var(--muted)' }}>Party:</span>{' '}
                                            <strong>{activeSource.party?.name ?? '—'}</strong>
                                        </div>
                                        <div>
                                            <span style={{ color: 'var(--muted)' }}>Reason:</span> {activeSource.reason}
                                        </div>
                                    </div>
                                    {activeSource.items.length > 0 && (
                                        <div className="card card--flush">
                                            <div className="table-wrap">
                                                <table className="table">
                                                    <thead>
                                                        <tr>
                                                            <th>Description</th>
                                                            <th className="r">Qty</th>
                                                            <th className="r">Unit Price</th>
                                                            <th className="r">Total</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {activeSource.items.map((item) => (
                                                            <tr key={item.id}>
                                                                <td style={{ whiteSpace: 'normal' }}>{item.description}</td>
                                                                <td className="r muted font-mono">{Number(item.quantity)}</td>
                                                                <td className="r muted font-mono">
                                                                    {formatMoney(item.unit_price, activeSource.currency_code)}
                                                                </td>
                                                                <td className="r bold font-mono">
                                                                    {formatMoney(item.line_total, activeSource.currency_code)}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Double-Entry Ledger Lines */}
                            <div className="drawer-item space-y-2.5">
                                <span className="section-label">Double-Entry Accounting Lines</span>
                                <div className="card card--flush">
                                    <div className="table-wrap">
                                        <table className="table">
                                            <thead>
                                                <tr>
                                                    <th>Account</th>
                                                    <th>Line Memo</th>
                                                    <th className="r">Debit (NPR)</th>
                                                    <th className="r">Credit (NPR)</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {activeDetail.lines.map((l, i) => (
                                                    <tr key={l.id ?? i}>
                                                        <td style={{ whiteSpace: 'normal' }}>
                                                            <div className="font-mono text-[12px]">
                                                                {l.account?.code} — {l.account?.name}
                                                            </div>
                                                            {(l.client?.name || l.vendor?.name) && (
                                                                <div className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                                                    {l.client?.name ?? l.vendor?.name}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td className="muted" style={{ whiteSpace: 'normal' }}>
                                                            <div>{l.description || '—'}</div>
                                                            {l.currency_code && l.currency_code !== 'NPR' && (
                                                                <div className="text-[11px] font-mono">
                                                                    {l.currency_code}{' '}
                                                                    {Number(l.fx_debit || 0) > 0 ? l.fx_debit : l.fx_credit} @{' '}
                                                                    {Number(l.exchange_rate || 1)}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td className="r font-mono">
                                                            {Number(l.debit_npr) > 0 ? formatMoney(l.debit_npr) : '—'}
                                                        </td>
                                                        <td className="r font-mono">
                                                            {Number(l.credit_npr) > 0 ? formatMoney(l.credit_npr) : '—'}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                            <tfoot>
                                                <tr>
                                                    <td colSpan={2}>Totals</td>
                                                    <td className="r font-mono">{formatMoney(activeDetail.total_debit_npr)}</td>
                                                    <td className="r font-mono">{formatMoney(activeDetail.total_credit_npr)}</td>
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            {/* Audit Trail, Reversal Links & Supporting Documents */}
                            <div className="drawer-item space-y-2.5">
                                <span className="section-label">Audit Trail, Reversals & Documents</span>
                                <div className="card divide-y text-[13px]" style={{ borderColor: 'var(--line)' }}>
                                    <div className="py-2 flex items-center justify-between gap-3">
                                        <span style={{ color: 'var(--muted)' }}>Created / Posted By</span>
                                        <span className="font-semibold text-right">
                                            {activeDetail.poster?.name ?? activeDetail.creator?.name ?? 'System'}
                                            {activeDetail.posted_at ? (
                                                <span className="ml-2 font-normal text-[11.5px]" style={{ color: 'var(--muted)' }}>
                                                    ({new Date(activeDetail.posted_at).toLocaleString()})
                                                </span>
                                            ) : null}
                                        </span>
                                    </div>

                                    {activeDetail.reverses_entry && (
                                        <div className="py-2 flex items-center justify-between gap-3">
                                            <span style={{ color: 'var(--muted)' }}>Reverses Original Entry</span>
                                            <button
                                                type="button"
                                                onClick={() => switchDrawerEntry(activeDetail.reverses_entry!.id)}
                                                className="linkbtn inline-flex items-center gap-1.5 font-mono text-[12.5px]"
                                            >
                                                <ArrowLeftRight className="w-3.5 h-3.5" />
                                                {activeDetail.reverses_entry.entry_number} ({activeDetail.reverses_entry.bs_date} BS)
                                            </button>
                                        </div>
                                    )}

                                    {activeDetail.reversed_by_entry && (
                                        <div className="py-2 flex items-center justify-between gap-3">
                                            <span style={{ color: 'var(--muted)' }}>Reversed By Entry</span>
                                            <button
                                                type="button"
                                                onClick={() => switchDrawerEntry(activeDetail.reversed_by_entry!.id)}
                                                className="linkbtn inline-flex items-center gap-1.5 font-mono text-[12.5px]"
                                            >
                                                <ArrowLeftRight className="w-3.5 h-3.5" />
                                                {activeDetail.reversed_by_entry.entry_number} ({activeDetail.reversed_by_entry.bs_date} BS)
                                            </button>
                                        </div>
                                    )}

                                    {activeSource && 'notes' in activeSource && activeSource.notes && (
                                        <div className="py-2 flex items-start justify-between gap-4">
                                            <span style={{ color: 'var(--muted)' }}>Source Notes</span>
                                            <span className="text-right max-w-md">{activeSource.notes}</span>
                                        </div>
                                    )}

                                    <div className="pt-2.5 flex flex-wrap items-center justify-between gap-3">
                                        <span style={{ color: 'var(--muted)' }}>Supporting Documents</span>
                                        <AttachmentCell
                                            entityType="journal_entry"
                                            entityId={activeDetail.id}
                                            attachments={activeDetail.attachments}
                                            canUpload={canCreate}
                                            onUploaded={() => {
                                                load();
                                                loadDetail(activeDetail.id);
                                            }}
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div
                            className="px-6 py-4 border-t flex flex-wrap items-center justify-end gap-2"
                            style={{ borderColor: 'var(--line)' }}
                        >
                            {error && <div className="alert alert--bad w-full">{error}</div>}
                            {activeDetail.status === 'draft' && canPost && (
                                <button
                                    type="button"
                                    onClick={() => postDraft(activeDetail.id)}
                                    className="btn btn--sm btn--primary"
                                >
                                    Post Entry
                                </button>
                            )}
                            {activeDetail.status === 'posted' && canReverse && activeDetail.corrected_elsewhere && (
                                <span className="mr-auto text-[12.5px]" style={{ color: 'var(--muted)' }}>
                                    {activeDetail.corrected_elsewhere}
                                </span>
                            )}
                            {activeDetail.status === 'posted' && canReverse && !activeDetail.corrected_elsewhere && (
                                <button
                                    type="button"
                                    onClick={() => reverseEntry(activeDetail.id)}
                                    className="btn btn--sm btn--danger"
                                >
                                    Reverse Entry
                                </button>
                            )}
                            <button type="button" onClick={closeDrawer} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                    </aside>
                </>
            )}
        </div>
    );
}
