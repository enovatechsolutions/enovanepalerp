import React, { useEffect, useState } from 'react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { Account, BankAccount } from '../types';

export function AccountsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('accounts.manage');
    const canPostJournal = hasPermission('journals.post');
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [newAcc, setNewAcc] = useState({ code: '', name: '', type: 'expense', normal_balance: 'debit' });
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
        });
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => {
            setBanks(r.data);
            const nprBank = r.data.find((b) => b.currency_code === 'NPR' && !b.is_cash) ?? r.data[0];
            if (nprBank) {
                setFundForm((f) => ({ ...f, bank_id: f.bank_id || String(nprBank.id) }));
            }
        });
    };

    useEffect(() => {
        load();
    }, []);

    const addAccount = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/accounts', { method: 'POST', body: JSON.stringify(newAcc) });
            setNewAcc({ code: '', name: '', type: 'expense', normal_balance: 'debit' });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create account');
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
                <form onSubmit={recordCapitalFunding} className="card space-y-3">
                    <div className="chead mb-0">
                        <h2>Record Share Capital / Opening Bank Funding</h2>
                        <p>Post initial capital (`3010`) or owner funding into Bank (`Dr Bank / Cr Equity or Liability`) so bank balances match real cash in bank.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
                        <select
                            required
                            value={fundForm.bank_id}
                            onChange={(e) => setFundForm({ ...fundForm, bank_id: e.target.value })}
                            className="select"
                        >
                            {banks.map((b) => (
                                <option key={b.id} value={b.id}>
                                    {b.account_name}
                                </option>
                            ))}
                        </select>
                        <select
                            required
                            value={fundForm.equity_account_id}
                            onChange={(e) => setFundForm({ ...fundForm, equity_account_id: e.target.value })}
                            className="select"
                        >
                            {accounts
                                .filter((a) => (a.type === 'equity' || a.type === 'liability') && a.sub_type !== 'header')
                                .map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.code} — {a.name}
                                    </option>
                                ))}
                        </select>
                        <DualDateInput value={fundForm.entry_date} onChange={(v) => setFundForm({ ...fundForm, entry_date: v })} />
                        <input
                            required
                            type="number"
                            step="0.01"
                            min="1"
                            placeholder="Amount NPR"
                            value={fundForm.amount_npr}
                            onChange={(e) => setFundForm({ ...fundForm, amount_npr: e.target.value })}
                            className="input font-mono"
                        />
                        <input
                            required
                            placeholder="Narration"
                            value={fundForm.description}
                            onChange={(e) => setFundForm({ ...fundForm, description: e.target.value })}
                            className="input"
                        />
                    </div>
                    <button type="submit" className="btn btn--primary btn--sm">
                        Post Bank Funding Entry
                    </button>
                </form>
            )}

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>Bank & Cash Accounts</h2>
                        <p>Active operating accounts and linked general ledger ledgers.</p>
                    </div>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Account Name</th>
                                <th className="hide-sm">Bank / Number</th>
                                <th>Currency</th>
                                <th className="hide-sm">COA Ledger</th>
                                <th className="r">Opening Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            {banks.map((b) => (
                                <tr key={b.id}>
                                    <td className="m-main">{b.account_name}</td>
                                    <td className="muted m-sub">
                                        {b.bank_name} {b.account_number ? `(${b.account_number})` : ''}
                                    </td>
                                    <td className="m-tag">
                                        <span className="pill pill--plain font-mono">{b.currency_code}</span>
                                    </td>
                                    <td className="muted font-mono text-xs hide-sm">
                                        {b.coa_account ? `${b.coa_account.code} — ${b.coa_account.name}` : b.coa_account_id}
                                    </td>
                                    <td className="r m-end bold font-mono">
                                        {formatMoney(b.opening_balance, b.currency_code)}
                                    </td>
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
                    <form onSubmit={addAccount} className="card__well grid grid-cols-1 md:grid-cols-5 gap-2.5">
                        <input
                            required
                            placeholder="Code (e.g. 5160)"
                            value={newAcc.code}
                            onChange={(e) => setNewAcc({ ...newAcc, code: e.target.value })}
                            className="input input--sm"
                        />
                        <input
                            required
                            placeholder="Account Name"
                            value={newAcc.name}
                            onChange={(e) => setNewAcc({ ...newAcc, name: e.target.value })}
                            className="input input--sm md:col-span-2"
                        />
                        <select
                            value={newAcc.type}
                            onChange={(e) => {
                                const type = e.target.value;
                                setNewAcc({
                                    ...newAcc,
                                    type,
                                    normal_balance: type === 'asset' || type === 'expense' ? 'debit' : 'credit',
                                });
                            }}
                            className="select select--sm"
                        >
                            <option value="asset">Asset</option>
                            <option value="liability">Liability</option>
                            <option value="equity">Equity</option>
                            <option value="revenue">Revenue</option>
                            <option value="expense">Expense</option>
                        </select>
                        <button type="submit" className="btn btn--sm btn--primary">
                            Add Account
                        </button>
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
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    );
}
