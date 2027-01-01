import React, { useEffect, useMemo, useState } from 'react';
import { Calculator, CheckCircle2 } from 'lucide-react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { adToBs } from '../lib/bikramSambat';
import { Account, BankAccount, FiscalYear, FixedAssetRow, Schedule2PoolRow, Vendor } from '../types';

const todayIso = () => new Date().toISOString().slice(0, 10);

function absorptionLabelForDate(adDate: string): string {
    const bs = adToBs(adDate);
    if (!bs) return '—';
    if (bs.month >= 4 && bs.month <= 9) return `${bs.month_name} (Shrawan–Poush): 3/3 (100%) absorbed`;
    if (bs.month >= 10 && bs.month <= 12) return `${bs.month_name} (Magh–Chaitra): 2/3 absorbed, 1/3 c/f`;
    return `${bs.month_name} (Baishakh–Ashadh): 1/3 absorbed, 2/3 c/f`;
}

export function FixedAssetsPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('assets.manage');

    const [tab, setTab] = useState<'register' | 'schedule2'>('register');
    const [assets, setAssets] = useState<FixedAssetRow[]>([]);
    const [depEntries, setDepEntries] = useState<
        { id: number; entry_date: string; bs_date: string; total_accounting_dep_npr: string; fiscal_year?: { code: string }; journal_entry?: { entry_number: string } }[]
    >([]);
    const [schedule2, setSchedule2] = useState<{
        fiscal_year: FiscalYear;
        accelerated_one_third: boolean;
        pools: Schedule2PoolRow[];
        totals: {
            total_tax_depreciation_npr: string;
            total_allowable_repair_npr: string;
            total_excess_repair_capitalized_npr: string;
            total_balancing_charge_income_npr: string;
        };
    } | null>(null);

    const [fiscalYears, setFiscalYears] = useState<FiscalYear[]>([]);
    const [selectedFyId, setSelectedFyId] = useState<string>('');
    const [accelerated, setAccelerated] = useState(false);

    const [assetAccounts, setAssetAccounts] = useState<Account[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [vendors, setVendors] = useState<Vendor[]>([]);

    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // Register Asset form
    const [name, setName] = useState('');
    const [taxPool, setTaxPool] = useState<'A' | 'B' | 'C' | 'D' | 'E'>('B');
    const [assetAccountId, setAssetAccountId] = useState('');
    const [vendorId, setVendorId] = useState('');
    const [acqDate, setAcqDate] = useState(todayIso());
    const [costNpr, setCostNpr] = useState('');
    const [salvageNpr, setSalvageNpr] = useState('0');
    const [usefulLife, setUsefulLife] = useState('5');
    const [postAcqJe, setPostAcqJe] = useState(true);
    const [bankId, setBankId] = useState('');

    // Post accounting depreciation form
    const [depDate, setDepDate] = useState(todayIso());
    const [depFraction, setDepFraction] = useState('1');

    // Disposal modal/inline
    const [disposingAsset, setDisposingAsset] = useState<FixedAssetRow | null>(null);
    const [disposalDate, setDisposalDate] = useState(todayIso());
    const [disposalProceeds, setDisposalProceeds] = useState('0');
    const [postDisposalJe, setPostDisposalJe] = useState(true);
    const [disposalBankId, setDisposalBankId] = useState('');

    // Pool opening / repair edit
    const [editingPool, setEditingPool] = useState<Schedule2PoolRow | null>(null);
    const [poolOpeningWdv, setPoolOpeningWdv] = useState('0');
    const [poolUnabsorbed, setPoolUnabsorbed] = useState('0');
    const [poolRepair, setPoolRepair] = useState('0');

    const loadAll = (fyIdOverride?: string, accelOverride?: boolean) => {
        const fyParam = fyIdOverride ?? selectedFyId;
        const accelParam = accelOverride ?? accelerated;
        const qs = new URLSearchParams();
        if (fyParam) qs.set('fiscal_year_id', fyParam);
        if (accelParam) qs.set('accelerated', '1');

        apiRequest<{ data: FixedAssetRow[]; depreciation_entries: typeof depEntries; schedule_2: typeof schedule2 }>(
            `/fixed-assets?${qs.toString()}`
        ).then((r) => {
            setAssets(r.data);
            setDepEntries(r.depreciation_entries);
            setSchedule2(r.schedule_2);
        });
    };

    useEffect(() => {
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years').then((r) => {
            setFiscalYears(r.data);
            const active = r.data.find((f) => f.is_active) ?? r.data[0];
            if (active) {
                setSelectedFyId(String(active.id));
                loadAll(String(active.id), accelerated);
            } else {
                loadAll();
            }
        });
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            const fixed = r.data.filter(
                (a) => a.type === 'asset' && a.sub_type === 'fixed_asset'
            );
            setAssetAccounts(fixed);
            if (fixed[0]) setAssetAccountId(String(fixed[0].id));
        });
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) => {
            const npr = r.data.filter((b) => b.currency_code === 'NPR' && b.is_active);
            setBanks(npr);
            const nonCash = npr.find((b) => !b.is_cash) ?? npr[0];
            if (nonCash) {
                setBankId(String(nonCash.id));
                setDisposalBankId(String(nonCash.id));
            }
        });
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
    }, []);

    useEffect(() => {
        if (selectedFyId) {
            loadAll(selectedFyId, accelerated);
        }
    }, [selectedFyId, accelerated]);

    const absorptionPreview = useMemo(() => absorptionLabelForDate(acqDate), [acqDate]);

    const registerAsset = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setNotice(null);
        try {
            await apiRequest('/fixed-assets', {
                method: 'POST',
                body: JSON.stringify({
                    name,
                    tax_pool: taxPool,
                    asset_account_id: Number(assetAccountId),
                    vendor_id: vendorId ? Number(vendorId) : null,
                    acquisition_date: acqDate,
                    cost_npr: Number(costNpr),
                    salvage_value_npr: Number(salvageNpr || 0),
                    useful_life_years: Number(usefulLife),
                    post_acquisition_je: postAcqJe,
                    bank_account_id: postAcqJe && bankId ? Number(bankId) : null,
                }),
            });
            setName('');
            setCostNpr('');
            setNotice('Fixed asset registered and absorption ratio computed.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to register fixed asset.');
        }
    };

    const postDepreciation = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedFyId) return;
        setError(null);
        setNotice(null);
        try {
            await apiRequest('/fixed-assets/depreciate', {
                method: 'POST',
                body: JSON.stringify({
                    fiscal_year_id: Number(selectedFyId),
                    entry_date: depDate,
                    fraction_of_year: Number(depFraction),
                }),
            });
            setNotice('Accounting depreciation journal (Dr 5200 / Cr 1590) posted.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to post depreciation.');
        }
    };

    const submitDisposal = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!disposingAsset) return;
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/fixed-assets/${disposingAsset.id}/dispose`, {
                method: 'POST',
                body: JSON.stringify({
                    disposal_date: disposalDate,
                    disposal_proceeds_npr: Number(disposalProceeds),
                    post_disposal_je: postDisposalJe,
                    bank_account_id: postDisposalJe && disposalBankId ? Number(disposalBankId) : null,
                }),
            });
            setDisposingAsset(null);
            setNotice('Asset disposed and ITA Schedule 2 pool proceeds updated.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Disposal failed.');
        }
    };

    const savePoolEdit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingPool || !selectedFyId) return;
        setError(null);
        try {
            await apiRequest('/fixed-assets/pool-balance', {
                method: 'POST',
                body: JSON.stringify({
                    fiscal_year_id: Number(selectedFyId),
                    tax_pool: editingPool.pool,
                    opening_wdv_npr: Number(poolOpeningWdv || 0),
                    unabsorbed_prior_additions_npr: Number(poolUnabsorbed || 0),
                    repair_expense_npr: Number(poolRepair || 0),
                }),
            });
            setEditingPool(null);
            setNotice(`Updated Pool ${editingPool.pool} opening WDV / repair figures.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update pool balance.');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Fixed Assets & ITA Schedule 2 Pool Depreciation"
                subtitle="Fixed Asset Register, Straight-Line Book Depreciation (5200/1590), and Nepal ITA 2058 Block A–E Tax Depreciation & Sec 16 (7%) Repair Schedule."
                actions={
                    <select
                        value={selectedFyId}
                        onChange={(e) => setSelectedFyId(e.target.value)}
                        className="select select--sm"
                    >
                        {fiscalYears.map((fy) => (
                            <option key={fy.id} value={fy.id}>
                                FY {fy.code} {fy.is_active ? '(Active)' : ''}
                            </option>
                        ))}
                    </select>
                }
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Fixed Asset tabs"
                items={[
                    { key: 'register', label: 'Asset Register & Book Depr.', count: assets.length },
                    { key: 'schedule2', label: 'ITA Schedule 2 Pool & 7% Repair Schedule' },
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}
            {notice && <div className="alert alert--good">{notice}</div>}

            {tab === 'register' && (
                <>
                    {canManage && (
                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                            <form onSubmit={registerAsset} className="card lg:col-span-2 space-y-3">
                                <div className="chead mb-0">
                                    <h2>Register Fixed Asset</h2>
                                    <p>BS Acquisition Month automatically assigns ITA Schedule 2 absorption (3/3, 2/3, or 1/3).</p>
                                </div>
                                <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                                    <div className="md:col-span-4">
                                        <label className="field-label">Asset Name *</label>
                                        <input
                                            required
                                            placeholder="e.g. MacBook Pro M4"
                                            value={name}
                                            onChange={(e) => setName(e.target.value)}
                                            className="input w-full"
                                        />
                                    </div>
                                    <div className="md:col-span-4">
                                        <label className="field-label">ITA Tax Pool *</label>
                                        <select
                                            value={taxPool}
                                            onChange={(e) => setTaxPool(e.target.value as typeof taxPool)}
                                            className="select w-full"
                                        >
                                            <option value="A">Pool A — Buildings (5%)</option>
                                            <option value="B">Pool B — IT, Furniture, Office (25%)</option>
                                            <option value="C">Pool C — Vehicles (20%)</option>
                                            <option value="D">Pool D — Machinery &amp; Other (15%)</option>
                                            <option value="E">Pool E — Intangibles (Straight Line)</option>
                                        </select>
                                    </div>
                                    <div className="md:col-span-4">
                                        <label className="field-label">Fixed Asset Account *</label>
                                        <select
                                            required
                                            value={assetAccountId}
                                            onChange={(e) => setAssetAccountId(e.target.value)}
                                            className="select w-full"
                                        >
                                            <option value="">Select Asset Account</option>
                                            {assetAccounts.map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    {a.code} — {a.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="md:col-span-5">
                                        <label className="field-label">Acquisition Date (BS / AD) *</label>
                                        <DualDateInput required value={acqDate} onChange={setAcqDate} ariaLabel="Acquisition date" />
                                    </div>
                                    <div className="md:col-span-3">
                                        <label className="field-label">Cost (NPR) *</label>
                                        <input
                                            required
                                            type="number"
                                            step="0.01"
                                            min="1"
                                            placeholder="e.g. 250000"
                                            value={costNpr}
                                            onChange={(e) => setCostNpr(e.target.value)}
                                            className="input text-right font-mono w-full"
                                        />
                                    </div>
                                    <div className="md:col-span-2">
                                        <label className="field-label">Salvage (NPR)</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="0.00"
                                            value={salvageNpr}
                                            onChange={(e) => setSalvageNpr(e.target.value)}
                                            className="input text-right font-mono w-full"
                                            title="Accounting Salvage Value (NPR)"
                                        />
                                    </div>
                                    <div className="md:col-span-2">
                                        <label className="field-label">Life (Years) *</label>
                                        <input
                                            required
                                            type="number"
                                            step="0.5"
                                            min="0.5"
                                            placeholder="e.g. 5"
                                            value={usefulLife}
                                            onChange={(e) => setUsefulLife(e.target.value)}
                                            className="input text-right font-mono w-full"
                                            title="Useful Life (Years)"
                                        />
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-end justify-between gap-3 text-xs pt-1">
                                    <span className="pill pill--info">Absorption: {absorptionPreview}</span>
                                    <div className="flex flex-wrap items-end gap-3">
                                        <div>
                                            <label className="field-label--sub">Vendor (Optional)</label>
                                            <select
                                                value={vendorId}
                                                onChange={(e) => setVendorId(e.target.value)}
                                                className="select select--sm"
                                            >
                                                <option value="">Select Vendor (Optional)</option>
                                                {vendors.map((v) => (
                                                    <option key={v.id} value={v.id}>
                                                        {v.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <label className="inline-flex items-center gap-1.5 font-medium pb-1.5 cursor-pointer">
                                            <input
                                                type="checkbox"
                                                checked={postAcqJe}
                                                onChange={(e) => setPostAcqJe(e.target.checked)}
                                            />
                                            Post Acquisition JE
                                        </label>
                                        {postAcqJe && (
                                            <div>
                                                <label className="field-label--sub">Payment Bank / Cash</label>
                                                <select
                                                    value={bankId}
                                                    onChange={(e) => setBankId(e.target.value)}
                                                    className="select select--sm"
                                                >
                                                    <option value="">Select Bank / Cash</option>
                                                    {banks.map((b) => (
                                                        <option key={b.id} value={b.id}>
                                                            {b.account_name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                <button type="submit" className="btn btn--primary">
                                    Register Fixed Asset
                                </button>
                            </form>

                            <form onSubmit={postDepreciation} className="card space-y-3">
                                <div className="chead mb-0">
                                    <h2>Post Book Depreciation</h2>
                                    <p>Posts Straight-Line Accounting Depreciation (`Dr 5200 / Cr 1590`).</p>
                                </div>
                                <div>
                                    <label className="field-label">Depreciation Date (BS / AD) *</label>
                                    <DualDateInput required value={depDate} onChange={setDepDate} ariaLabel="Depreciation entry date" />
                                </div>
                                <div>
                                    <label className="field-label">Period Fraction</label>
                                    <select
                                        value={depFraction}
                                        onChange={(e) => setDepFraction(e.target.value)}
                                        className="select w-full"
                                    >
                                        <option value="1">Full Year (12/12)</option>
                                        <option value="0.5">Half Year (6/12)</option>
                                        <option value="0.25">Quarterly (3/12)</option>
                                        <option value="0.083333">Monthly (1/12)</option>
                                    </select>
                                </div>
                                <button type="submit" className="btn btn--dark w-full">
                                    <Calculator className="w-4 h-4" /> Post Accounting Depreciation
                                </button>
                                <div className="text-xs muted">
                                    Posted runs: {depEntries.length}
                                    {depEntries[0]
                                        ? ` · Latest: ${depEntries[0].bs_date} (${formatMoney(depEntries[0].total_accounting_dep_npr)})`
                                        : ''}
                                </div>
                            </form>
                        </div>
                    )}

                    {disposingAsset && (
                        <form onSubmit={submitDisposal} className="card space-y-3" style={{ borderColor: 'var(--accent)' }}>
                            <div className="flex items-center justify-between">
                                <div className="chead mb-0">
                                    <h2>Dispose Asset — {disposingAsset.asset_code} ({disposingAsset.name})</h2>
                                    <p>Proceeds reduce Pool {disposingAsset.tax_pool} depreciation base under ITA Schedule 2.</p>
                                </div>
                                <button type="button" onClick={() => setDisposingAsset(null)} className="btn btn--sm btn--ghost">
                                    Cancel
                                </button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                                <div className="md:col-span-4">
                                    <label className="field-label">Disposal Date (BS / AD) *</label>
                                    <DualDateInput required value={disposalDate} onChange={setDisposalDate} ariaLabel="Disposal date" />
                                </div>
                                <div className="md:col-span-3">
                                    <label className="field-label">Sale / Disposal Proceeds (NPR) *</label>
                                    <input
                                        required
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={disposalProceeds}
                                        onChange={(e) => setDisposalProceeds(e.target.value)}
                                        className="input text-right font-mono w-full"
                                    />
                                </div>
                                <div className="md:col-span-2 pb-2">
                                    <label className="inline-flex items-center gap-2 text-xs font-medium cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={postDisposalJe}
                                            onChange={(e) => setPostDisposalJe(e.target.checked)}
                                        />
                                        Post Disposal JE (5220)
                                    </label>
                                </div>
                                {postDisposalJe && (
                                    <div className="md:col-span-3">
                                        <label className="field-label">Proceeds Bank / Cash</label>
                                        <select
                                            value={disposalBankId}
                                            onChange={(e) => setDisposalBankId(e.target.value)}
                                            className="select w-full"
                                        >
                                            <option value="">Select Bank / Cash</option>
                                            {banks.map((b) => (
                                                <option key={b.id} value={b.id}>
                                                    {b.account_name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}
                            </div>
                            <button type="submit" className="btn btn--danger">
                                Confirm Asset Disposal
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Fixed Asset Register</h2>
                                <p>Active and disposed assets mapped to NFRS Book Accounts and ITA 2058 Tax Pools.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Asset Code</th>
                                        <th>Name &amp; Account</th>
                                        <th>Pool</th>
                                        <th className="hide-sm">Acquired (AD / BS)</th>
                                        <th>Absorption</th>
                                        <th className="r">Cost (NPR)</th>
                                        <th className="r">Book Accum. Dep</th>
                                        <th className="r">Book NBV</th>
                                        <th>Status</th>
                                        <th className="r">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {assets.map((a) => {
                                        const nbv = Number(a.cost_npr) - Number(a.accumulated_accounting_dep_npr);
                                        return (
                                            <tr key={a.id}>
                                                <td className="font-mono font-semibold">{a.asset_code}</td>
                                                <td className="m-main">
                                                    <div className="font-semibold">{a.name}</div>
                                                    <div className="text-xs muted">
                                                        {a.asset_account?.code} {a.asset_account?.name}
                                                    </div>
                                                </td>
                                                <td>
                                                    <span className="pill pill--plain">Pool {a.tax_pool}</span>
                                                </td>
                                                <td className="hide-sm muted">
                                                    {a.acquisition_date} ({a.bs_date})
                                                </td>
                                                <td className="font-mono text-xs">{a.absorption_thirds}/3</td>
                                                <td className="r font-mono">{formatMoney(a.cost_npr)}</td>
                                                <td className="r font-mono">{formatMoney(a.accumulated_accounting_dep_npr)}</td>
                                                <td className="r m-end bold font-mono">{formatMoney(nbv)}</td>
                                                <td className="m-tag">
                                                    <span className={a.status === 'active' ? 'pill pill--good' : 'pill pill--bad'}>
                                                        {a.status}
                                                    </span>
                                                </td>
                                                <td className="r m-act">
                                                    {a.status === 'active' && canManage && (
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setDisposingAsset(a);
                                                                setDisposalDate(todayIso());
                                                                setDisposalProceeds('0');
                                                            }}
                                                            className="btn btn--sm btn--ghost"
                                                        >
                                                            Dispose
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                    {assets.length === 0 && (
                                        <tr>
                                            <td colSpan={10} className="text-center py-6 muted">
                                                No fixed assets registered yet.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'schedule2' && schedule2 && (
                <div className="space-y-4">
                    <div className="card flex flex-wrap items-center justify-between gap-3">
                        <div className="text-xs leading-relaxed">
                            <strong>ITA 2058 Schedule 2 &amp; Section 16 (7% Repair Limit):</strong> Additions in Shrawan–Poush absorb{' '}
                            <strong>3/3</strong>, Magh–Chaitra <strong>2/3</strong>, and Baishakh–Ashadh <strong>1/3</strong>. Unabsorbed
                            portions and excess repairs above 7% roll automatically into next year&apos;s opening base.
                        </div>
                        <label className="inline-flex items-center gap-2 text-xs font-semibold">
                            <input
                                type="checkbox"
                                checked={accelerated}
                                onChange={(e) => setAccelerated(e.target.checked)}
                            />
                            Special Industry +1/3 Accelerated Rate
                        </label>
                    </div>

                    {editingPool && (
                        <form onSubmit={savePoolEdit} className="card space-y-3" style={{ borderColor: 'var(--accent)' }}>
                            <div className="flex items-center justify-between">
                                <div className="chead mb-0">
                                    <h2>Edit {editingPool.label} — FY {schedule2.fiscal_year.code}</h2>
                                    <p>Set opening WDV (if migrating prior balances) or pool repair expense for Sec 16 7% cap.</p>
                                </div>
                                <button type="button" onClick={() => setEditingPool(null)} className="btn btn--sm btn--ghost">
                                    Cancel
                                </button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div>
                                    <label className="field-label">Opening WDV (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={poolOpeningWdv}
                                        onChange={(e) => setPoolOpeningWdv(e.target.value)}
                                        className="input w-full text-right font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Prior Unabsorbed Additions (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={poolUnabsorbed}
                                        onChange={(e) => setPoolUnabsorbed(e.target.value)}
                                        className="input w-full text-right font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Actual Pool Repair Expense (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        value={poolRepair}
                                        onChange={(e) => setPoolRepair(e.target.value)}
                                        className="input w-full text-right font-mono"
                                    />
                                </div>
                            </div>
                            <button type="submit" className="btn btn--primary">
                                <CheckCircle2 className="w-4 h-4" /> Save Pool Parameters
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>Schedule 2 Tax Depreciation &amp; Sec 16 Repair Schedule — FY {schedule2.fiscal_year.code}</h2>
                                <p>
                                    Total Tax Depreciation: <strong className="font-mono">NPR {formatMoney(schedule2.totals.total_tax_depreciation_npr)}</strong> ·
                                    Allowable Repairs: <strong className="font-mono">NPR {formatMoney(schedule2.totals.total_allowable_repair_npr)}</strong> ·
                                    Excess Repair Capitalized: <strong className="font-mono">NPR {formatMoney(schedule2.totals.total_excess_repair_capitalized_npr)}</strong>
                                </p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table">
                                <thead>
                                    <tr>
                                        <th>Pool</th>
                                        <th className="r">Rate</th>
                                        <th className="r">Opening + Prior</th>
                                        <th className="r">Absorbed Add.</th>
                                        <th className="r">Unabsorbed c/f</th>
                                        <th className="r">Disposals</th>
                                        <th className="r">Depr. Base</th>
                                        <th className="r">Tax Depr.</th>
                                        <th className="r">Closing WDV</th>
                                        <th className="r">Repair (Allow / Cap)</th>
                                        <th className="r">Next Yr Base</th>
                                        <th className="r">Edit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {schedule2.pools.map((p) => {
                                        const openTotal = Number(p.opening_wdv_npr) + Number(p.prior_unabsorbed_npr);
                                        return (
                                            <tr key={p.pool}>
                                                <td>
                                                    <div className="font-semibold">Pool {p.pool}</div>
                                                    <div className="text-[11px] muted">{p.label.replace(`Pool ${p.pool} — `, '')}</div>
                                                </td>
                                                <td className="r font-mono">
                                                    {p.pool === 'E' ? 'SLM' : `${p.effective_rate_percent}%`}
                                                </td>
                                                <td className="r font-mono">{formatMoney(openTotal)}</td>
                                                <td className="r font-mono">{formatMoney(p.absorbed_additions_npr)}</td>
                                                <td className="r font-mono muted">{formatMoney(p.unabsorbed_additions_npr)}</td>
                                                <td className="r font-mono">{formatMoney(p.disposal_proceeds_npr)}</td>
                                                <td className="r font-mono font-semibold">{formatMoney(p.depreciation_base_npr)}</td>
                                                <td className="r font-mono font-bold text-emerald-700">
                                                    {formatMoney(p.tax_depreciation_npr)}
                                                </td>
                                                <td className="r font-mono">{formatMoney(p.closing_wdv_npr)}</td>
                                                <td className="r font-mono text-xs">
                                                    {formatMoney(p.allowable_repair_npr)} / {formatMoney(p.excess_repair_capitalized_npr)}
                                                </td>
                                                <td className="r font-mono font-semibold">{formatMoney(p.next_year_opening_base_npr)}</td>
                                                <td className="r">
                                                    {canManage && (
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setEditingPool(p);
                                                                setPoolOpeningWdv(p.opening_wdv_npr);
                                                                setPoolUnabsorbed(p.prior_unabsorbed_npr);
                                                                setPoolRepair(p.repair_actual_npr);
                                                            }}
                                                            className="btn btn--sm btn--ghost"
                                                        >
                                                            Edit
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            )}
        </div>
    );
}
