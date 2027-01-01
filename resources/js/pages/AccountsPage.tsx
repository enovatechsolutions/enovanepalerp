import React, { useEffect, useState } from 'react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, BankAccount, Currency, CurrencyList } from '../types';

export function AccountsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('accounts.manage');
    const canPostJournal = hasPermission('journals.post');
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [currencies, setCurrencies] = useState<Currency[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [newAcc, setNewAcc] = useState({
        code: '',
        name: '',
        type: 'expense',
        sub_type: '',
        normal_balance: 'debit',
    });
    const [showNewBank, setShowNewBank] = useState(false);
    const [newBank, setNewBank] = useState({
        account_name: '',
        bank_name: '',
        account_number: '',
        branch: '',
        swift_code: '',
        currency_code: 'NPR',
        coa_account_id: '',
        is_cash: false,
    });
    const [editBank, setEditBank] = useState<BankAccount | null>(null);
    const [editBankForm, setEditBankForm] = useState({
        account_name: '',
        bank_name: '',
        account_number: '',
        branch: '',
        swift_code: '',
        is_active: true,
        sync_coa_name: true,
    });
    const [editAcc, setEditAcc] = useState<Account | null>(null);
    const [editAccForm, setEditAccForm] = useState({
        code: '',
        name: '',
        sub_type: '',
        is_active: true,
    });
    const [fundForm, setFundForm] = useState({
        bank_id: '',
        equity_account_id: '',
        entry_date: new Date().toISOString().slice(0, 10),
        amount_npr: '',
        description: 'Share Capital / Opening Bank Funding',
    });

    const load = () => {
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            setAccounts(r.data);
            const eq = r.data.find((a) => a.code === '3010') ?? r.data.find((a) => a.type === 'equity' && a.sub_type !== 'header');
            if (eq) {
                setFundForm((f) => ({ ...f, equity_account_id: f.equity_account_id || String(eq.id) }));
            }
            const firstBankCoa = r.data.find((a) => a.type === 'asset' && a.sub_type === 'bank')
                ?? r.data.find((a) => a.type === 'asset' && a.sub_type !== 'header');
            if (firstBankCoa) {
                setNewBank((b) => ({ ...b, coa_account_id: b.coa_account_id || String(firstBankCoa.id) }));
            }
        });
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => {
            setBanks(r.data);
            const nprBank = r.data.find((b) => b.currency_code === 'NPR' && !b.is_cash && b.is_active) ?? r.data[0];
            if (nprBank) {
                setFundForm((f) => ({ ...f, bank_id: f.bank_id || String(nprBank.id) }));
            }
        });
        apiRequest<CurrencyList>('/currencies').then((r) => setCurrencies(r.currencies)).catch(() => {});
    };

    useEffect(() => {
        load();
    }, []);

    const addAccount = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/accounts', {
                method: 'POST',
                body: JSON.stringify({
                    ...newAcc,
                    sub_type: newAcc.sub_type || null,
                }),
            });
            setNewAcc({ code: '', name: '', type: 'expense', sub_type: '', normal_balance: 'debit' });
            setMessage('Ledger account created.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create account');
        }
    };

    const addBank = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/bank-accounts', {
                method: 'POST',
                body: JSON.stringify({
                    ...newBank,
                    coa_account_id: Number(newBank.coa_account_id),
                }),
            });
            setNewBank((prev) => ({
                ...prev,
                account_name: '',
                bank_name: '',
                account_number: '',
                branch: '',
                swift_code: '',
                is_cash: false,
            }));
            setShowNewBank(false);
            setMessage('Bank / cash account created.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create bank account');
        }
    };

    const openEditBank = (b: BankAccount) => {
        setEditBank(b);
        setEditBankForm({
            account_name: b.account_name,
            bank_name: b.bank_name ?? '',
            account_number: b.account_number ?? '',
            branch: b.branch ?? '',
            swift_code: b.swift_code ?? '',
            is_active: b.is_active,
            sync_coa_name: true,
        });
    };

    const saveBank = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editBank) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/bank-accounts/${editBank.id}`, {
                method: 'PUT',
                body: JSON.stringify({
                    account_name: editBankForm.account_name,
                    bank_name: editBankForm.bank_name || null,
                    account_number: editBankForm.account_number || null,
                    branch: editBankForm.branch || null,
                    swift_code: editBankForm.swift_code || null,
                    is_active: editBankForm.is_active,
                }),
            });
            if (editBankForm.sync_coa_name && editBank.coa_account_id) {
                await apiRequest(`/accounts/${editBank.coa_account_id}`, {
                    method: 'PUT',
                    body: JSON.stringify({ name: editBankForm.account_name }),
                });
            }
            setEditBank(null);
            setMessage('Bank account updated.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update bank account');
        }
    };

    const openEditAcc = (a: Account) => {
        setEditAcc(a);
        setEditAccForm({
            code: a.code,
            name: a.name,
            sub_type: a.sub_type ?? '',
            is_active: a.is_active,
        });
    };

    const saveAcc = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editAcc) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/accounts/${editAcc.id}`, {
                method: 'PUT',
                body: JSON.stringify({
                    code: editAccForm.code,
                    name: editAccForm.name,
                    sub_type: editAccForm.sub_type || null,
                    is_active: editAccForm.is_active,
                }),
            });
            setEditAcc(null);
            setMessage('Chart of Accounts entry updated.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update account');
        }
    };

    const recordCapitalFunding = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        const bank = banks.find((b) => String(b.id) === fundForm.bank_id);
        if (!bank) return;
        try {
            await apiRequest('/journal-entries', {
                method: 'POST',
                body: JSON.stringify({
                    entry_date: fundForm.entry_date,
                    description: fundForm.description,
                    post_immediately: true,
                    lines: [
                        {
                            account_id: bank.coa_account_id,
                            description: `Opening / Capital deposit into ${bank.account_name}`,
                            debit_npr: Number(fundForm.amount_npr),
                            credit_npr: 0,
                        },
                        {
                            account_id: Number(fundForm.equity_account_id),
                            description: fundForm.description,
                            debit_npr: 0,
                            credit_npr: Number(fundForm.amount_npr),
                        },
                    ],
                }),
            });
            setFundForm((f) => ({ ...f, amount_npr: '' }));
            setMessage('Opening Bank / Capital funding posted cleanly to General Ledger.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post funding journal entry');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Chart of Accounts & Bank / Cash Accounts"
                subtitle="Double-entry accounts mapped for Nepal VAT, TDS, AR/AP, and multi-currency banking."
            />

            {message && <div className="alert alert--good">{message}</div>}
            {error && <div className="alert alert--bad">{error}</div>}

            {canPostJournal && (
                <form onSubmit={recordCapitalFunding} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Record Share Capital / Opening Bank Funding</h2>
                        <p>Post initial capital (`3010`) or owner funding into Bank (`Dr Bank / Cr Equity or Liability`) so bank balances match real cash in bank.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                        <div className="md:col-span-3">
                            <label className="field-label">Destination Bank / Cash *</label>
                            <select
                                required
                                value={fundForm.bank_id}
                                onChange={(e) => setFundForm({ ...fundForm, bank_id: e.target.value })}
                                className="select w-full"
                            >
                                <option value="">Select Bank / Cash Account</option>
                                {banks.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.account_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="md:col-span-3">
                            <label className="field-label">Credit Equity / Liability Account *</label>
                            <select
                                required
                                value={fundForm.equity_account_id}
                                onChange={(e) => setFundForm({ ...fundForm, equity_account_id: e.target.value })}
                                className="select w-full"
                            >
                                <option value="">Select Source Account</option>
                                {accounts
                                    .filter((a) => (a.type === 'equity' || a.type === 'liability') && a.sub_type !== 'header')
                                    .map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.code} — {a.name}
                                        </option>
                                    ))}
                            </select>
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label">Funding Date (BS / AD) *</label>
                            <DualDateInput value={fundForm.entry_date} onChange={(v) => setFundForm({ ...fundForm, entry_date: v })} />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">Amount (NPR) *</label>
                            <input
                                required
                                type="number"
                                step="0.01"
                                min="1"
                                placeholder="e.g. 500000"
                                value={fundForm.amount_npr}
                                onChange={(e) => setFundForm({ ...fundForm, amount_npr: e.target.value })}
                                className="input font-mono text-right w-full"
                            />
                        </div>
                        <div className="md:col-span-12">
                            <label className="field-label">Narration / Reference *</label>
                            <input
                                required
                                placeholder="e.g. Share Capital / Opening Bank Funding"
                                value={fundForm.description}
                                onChange={(e) => setFundForm({ ...fundForm, description: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                    </div>
                    <button type="submit" className="btn btn--primary btn--sm">
                        Post Bank Funding Entry
                    </button>
                </form>
            )}

            <section className="card card--flush">
                <div className="card__head flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2>Bank & Cash Accounts</h2>
                        <p>Rename seeded banks, deactivate unused currency accounts, or add new bank/cash accounts.</p>
                    </div>
                    {canManage && (
                        <button type="button" onClick={() => setShowNewBank((v) => !v)} className="btn btn--sm btn--primary">
                            {showNewBank ? 'Cancel' : '+ Add Bank Account'}
                        </button>
                    )}
                </div>

                {canManage && showNewBank && (
                    <form onSubmit={addBank} className="card__well grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                        <div>
                            <label className="field-label--sub">Display Name *</label>
                            <input
                                required
                                placeholder="e.g. Global IME — NPR"
                                value={newBank.account_name}
                                onChange={(e) => setNewBank({ ...newBank, account_name: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div>
                            <label className="field-label--sub">Bank Name</label>
                            <input
                                placeholder="e.g. Global IME Bank Ltd."
                                value={newBank.bank_name}
                                onChange={(e) => setNewBank({ ...newBank, bank_name: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div>
                            <label className="field-label--sub">Account Number</label>
                            <input
                                placeholder="e.g. 0101010012345"
                                value={newBank.account_number}
                                onChange={(e) => setNewBank({ ...newBank, account_number: e.target.value })}
                                className="input input--sm font-mono w-full"
                            />
                        </div>
                        <div>
                            <label className="field-label--sub">Branch</label>
                            <input
                                placeholder="e.g. Lalitpur"
                                value={newBank.branch}
                                onChange={(e) => setNewBank({ ...newBank, branch: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div>
                            <label className="field-label--sub">SWIFT Code (Optional)</label>
                            <input
                                placeholder="e.g. GLBBNPKA"
                                value={newBank.swift_code}
                                onChange={(e) => setNewBank({ ...newBank, swift_code: e.target.value })}
                                className="input input--sm font-mono w-full"
                            />
                        </div>
                        <div>
                            <label className="field-label--sub">Currency</label>
                            <select
                                value={newBank.currency_code}
                                onChange={(e) => setNewBank({ ...newBank, currency_code: e.target.value })}
                                className="select select--sm w-full"
                            >
                                {(currencies.length ? currencies.map((c) => c.code) : ['NPR', 'USD', 'EUR', 'GBP', 'AUD', 'INR']).map((code) => (
                                    <option key={code} value={code}>
                                        {code}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="field-label--sub">Linked COA Account *</label>
                            <select
                                required
                                value={newBank.coa_account_id}
                                onChange={(e) => setNewBank({ ...newBank, coa_account_id: e.target.value })}
                                className="select select--sm w-full"
                            >
                                <option value="">Select Asset Account</option>
                                {accounts
                                    .filter((a) => a.type === 'asset' && a.sub_type !== 'header')
                                    .map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.code} — {a.name}
                                        </option>
                                    ))}
                            </select>
                        </div>
                        <div className="flex items-center justify-between gap-2 pb-1">
                            <label className="flex items-center gap-1.5 text-xs font-medium cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={newBank.is_cash}
                                    onChange={(e) => setNewBank({ ...newBank, is_cash: e.target.checked })}
                                    className="accent-[var(--accent)]"
                                />
                                Cash account
                            </label>
                            <button type="submit" className="btn btn--sm btn--primary">
                                Save Bank
                            </button>
                        </div>
                    </form>
                )}

                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Account Name</th>
                                <th className="hide-sm">Bank / Number</th>
                                <th>Currency</th>
                                <th className="hide-sm">COA Ledger</th>
                                <th>Status</th>
                                <th className="r">Opening Balance</th>
                                {canManage && <th className="r">Actions</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {banks.map((b) => (
                                <tr key={b.id}>
                                    <td className="m-main">{b.account_name}</td>
                                    <td className="muted m-sub">
                                        {b.bank_name ?? '—'} {b.account_number ? `(${b.account_number})` : ''}
                                        {b.branch ? ` · ${b.branch}` : ''}
                                    </td>
                                    <td className="m-tag">
                                        <span className="pill pill--plain font-mono">{b.currency_code}</span>
                                    </td>
                                    <td className="muted font-mono text-xs hide-sm">
                                        {b.coa_account ? `${b.coa_account.code} — ${b.coa_account.name}` : b.coa_account_id}
                                    </td>
                                    <td>
                                        <span className={`pill ${b.is_active ? 'pill--good' : 'pill--plain'}`}>
                                            {b.is_active ? 'Active' : 'Inactive'}
                                        </span>
                                    </td>
                                    <td className="r m-end bold font-mono">
                                        {formatMoney(b.opening_balance, b.currency_code)}
                                    </td>
                                    {canManage && (
                                        <td className="r">
                                            <button type="button" onClick={() => openEditBank(b)} className="btn btn--sm">
                                                Edit
                                            </button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>Chart of Accounts</h2>
                        <p>Structured asset, liability, equity, revenue, and expense ledger codes.</p>
                    </div>
                </div>
                {canManage && (
                    <form onSubmit={addAccount} className="card__well grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end">
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Account Code *</label>
                            <input
                                required
                                placeholder="e.g. 5160"
                                value={newAcc.code}
                                onChange={(e) => setNewAcc({ ...newAcc, code: e.target.value })}
                                className="input input--sm font-mono w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label--sub">Account Name *</label>
                            <input
                                required
                                placeholder="e.g. Cloud Infrastructure Hosting"
                                value={newAcc.name}
                                onChange={(e) => setNewAcc({ ...newAcc, name: e.target.value })}
                                className="input input--sm w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Account Type</label>
                            <select
                                value={newAcc.type}
                                onChange={(e) => {
                                    const type = e.target.value;
                                    setNewAcc({
                                        ...newAcc,
                                        type,
                                        sub_type: type === 'asset' ? 'bank' : '',
                                        normal_balance: type === 'asset' || type === 'expense' ? 'debit' : 'credit',
                                    });
                                }}
                                className="select select--sm w-full"
                            >
                                <option value="asset">Asset</option>
                                <option value="liability">Liability</option>
                                <option value="equity">Equity</option>
                                <option value="revenue">Revenue</option>
                                <option value="expense">Expense</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label--sub">Sub-Type</label>
                            <select
                                value={newAcc.sub_type}
                                onChange={(e) => setNewAcc({ ...newAcc, sub_type: e.target.value })}
                                className="select select--sm w-full"
                            >
                                <option value="">Default Sub-Type</option>
                                <option value="bank">Bank Account (Cash Flow)</option>
                                <option value="cash">Cash in Hand (Cash Flow)</option>
                                <option value="fixed_asset">Fixed Asset</option>
                                <option value="operating_expense">Operating Expense</option>
                                <option value="cost_of_sales">Cost of Sales</option>
                                <option value="current_liability">Current Liability</option>
                                <option value="equity">Equity</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <button type="submit" className="btn btn--sm btn--primary w-full">
                                Add Account
                            </button>
                        </div>
                    </form>
                )}
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Account Name</th>
                                <th>Type</th>
                                <th className="hide-sm">Normal Balance</th>
                                <th className="hide-sm">Control</th>
                                {canManage && <th className="r">Actions</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {accounts.map((a) => (
                                <tr key={a.id}>
                                    <td className="m-end font-mono text-xs">{a.code}</td>
                                    <td className={`m-main ${a.sub_type === 'header' ? 'font-bold' : ''}`}>{a.name}</td>
                                    <td className="m-tag">
                                        <span className={`pill ${a.sub_type === 'header' ? 'pill--accent' : 'pill--plain'} uppercase`}>
                                            {a.type}
                                        </span>
                                    </td>
                                    <td className="muted uppercase text-xs m-sub">{a.normal_balance}</td>
                                    <td className="muted text-xs hide-sm">{a.is_control_account ? 'System Control' : '—'}</td>
                                    {canManage && (
                                        <td className="r">
                                            {a.sub_type !== 'header' && (
                                                <button type="button" onClick={() => openEditAcc(a)} className="btn btn--sm">
                                                    Edit
                                                </button>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {editBank && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
                    <div className="card w-full max-w-md space-y-4 p-5">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h3 className="text-base font-semibold">Edit Bank / Cash Account</h3>
                                <p className="muted text-xs">Update details for your company bank ({editBank.currency_code})</p>
                            </div>
                            <button type="button" onClick={() => setEditBank(null)} className="btn btn--sm">
                                Cancel
                            </button>
                        </div>
                        <form onSubmit={saveBank} className="space-y-3">
                            <div>
                                <label className="field-label">Display Name *</label>
                                <input
                                    required
                                    placeholder="e.g. Global IME — NPR Operating"
                                    className="input w-full"
                                    value={editBankForm.account_name}
                                    onChange={(e) => setEditBankForm({ ...editBankForm, account_name: e.target.value })}
                                />
                            </div>
                            <div>
                                <label className="field-label">Bank Name</label>
                                <input
                                    className="input w-full"
                                    value={editBankForm.bank_name}
                                    onChange={(e) => setEditBankForm({ ...editBankForm, bank_name: e.target.value })}
                                    placeholder="e.g. Global IME Bank Ltd."
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-2.5">
                                <div>
                                    <label className="field-label">Account Number</label>
                                    <input
                                        placeholder="e.g. 0101010012345"
                                        className="input w-full font-mono"
                                        value={editBankForm.account_number}
                                        onChange={(e) => setEditBankForm({ ...editBankForm, account_number: e.target.value })}
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Branch</label>
                                    <input
                                        placeholder="e.g. Lalitpur"
                                        className="input w-full"
                                        value={editBankForm.branch}
                                        onChange={(e) => setEditBankForm({ ...editBankForm, branch: e.target.value })}
                                    />
                                </div>
                            </div>
                            <div>
                                <label className="field-label">SWIFT Code</label>
                                <input
                                    placeholder="e.g. GLBBNPKA"
                                    className="input w-full font-mono"
                                    value={editBankForm.swift_code}
                                    onChange={(e) => setEditBankForm({ ...editBankForm, swift_code: e.target.value })}
                                />
                            </div>
                            <div className="flex flex-col gap-1.5 text-xs">
                                <label className="flex items-center gap-2 font-medium">
                                    <input
                                        type="checkbox"
                                        checked={editBankForm.sync_coa_name}
                                        onChange={(e) => setEditBankForm({ ...editBankForm, sync_coa_name: e.target.checked })}
                                    />
                                    Also rename linked COA account ({editBank.coa_account?.code}) to match Display Name
                                </label>
                                <label className="flex items-center gap-2 font-medium">
                                    <input
                                        type="checkbox"
                                        checked={editBankForm.is_active}
                                        onChange={(e) => setEditBankForm({ ...editBankForm, is_active: e.target.checked })}
                                    />
                                    Active
                                </label>
                            </div>
                            <div className="flex justify-end gap-2 pt-2">
                                <button type="button" onClick={() => setEditBank(null)} className="btn btn--sm">
                                    Cancel
                                </button>
                                <button type="submit" className="btn btn--sm btn--primary">
                                    Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {editAcc && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
                    <div className="card w-full max-w-md space-y-4 p-5">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h3 className="text-base font-semibold">Edit Ledger Account</h3>
                                <p className="muted text-xs">{editAcc.code} — {editAcc.name}</p>
                            </div>
                            <button type="button" onClick={() => setEditAcc(null)} className="btn btn--sm">
                                Cancel
                            </button>
                        </div>
                        <form onSubmit={saveAcc} className="space-y-3">
                            <div>
                                <label className="field-label">Account Code *</label>
                                <input
                                    required
                                    placeholder="e.g. 5120"
                                    className="input w-full font-mono"
                                    value={editAccForm.code}
                                    onChange={(e) => setEditAccForm({ ...editAccForm, code: e.target.value })}
                                />
                            </div>
                            <div>
                                <label className="field-label">Account Name *</label>
                                <input
                                    required
                                    placeholder="e.g. Software Subscriptions & Licenses"
                                    className="input w-full"
                                    value={editAccForm.name}
                                    onChange={(e) => setEditAccForm({ ...editAccForm, name: e.target.value })}
                                />
                            </div>
                            <label className="flex items-center gap-2 text-xs font-medium">
                                <input
                                    type="checkbox"
                                    checked={editAccForm.is_active}
                                    onChange={(e) => setEditAccForm({ ...editAccForm, is_active: e.target.checked })}
                                />
                                Active
                            </label>
                            <div className="flex justify-end gap-2 pt-2">
                                <button type="button" onClick={() => setEditAcc(null)} className="btn btn--sm">
                                    Cancel
                                </button>
                                <button type="submit" className="btn btn--sm btn--primary">
                                    Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
