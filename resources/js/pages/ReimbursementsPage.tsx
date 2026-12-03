import React, { useEffect, useMemo, useState } from 'react';
import { AlertTriangle, CheckCircle2, Plus, ShieldAlert, Trash2 } from 'lucide-react';
import { AttachmentCell } from '../components/AttachmentCell';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import {
    Account,
    BankAccount,
    Employee,
    ExpenseClaimRow,
    TaxRate,
    TdsCategory,
    Vendor,
} from '../types';

interface ClaimLineForm {
    expense_date: string;
    expense_account_id: string;
    vendor_id: string;
    vendor_name: string;
    vendor_pan: string;
    vendor_invoice_no: string;
    invoice_type: 'full_tax_invoice' | 'abbreviated_tax_invoice' | 'pan_bill' | 'no_bill';
    buyer_pan_matches_company: boolean;
    payment_method_by_claimant: 'bank_transfer' | 'card_wallet' | 'cheque' | 'cash';
    cash_exception_reason: string;
    description: string;
    subtotal_npr: string;
    tax_rate_id: string;
    vat_claimability: 'full' | 'partial' | 'none';
    claimable_ratio: string;
    tds_category_id: string;
}

const todayIso = () => new Date().toISOString().slice(0, 10);

const emptyLine = (date: string): ClaimLineForm => ({
    expense_date: date,
    expense_account_id: '',
    vendor_id: '',
    vendor_name: '',
    vendor_pan: '',
    vendor_invoice_no: '',
    invoice_type: 'pan_bill',
    buyer_pan_matches_company: true,
    payment_method_by_claimant: 'bank_transfer',
    cash_exception_reason: '',
    description: '',
    subtotal_npr: '0',
    tax_rate_id: '',
    vat_claimability: 'none',
    claimable_ratio: '1',
    tds_category_id: '',
});

const statusBadge = (status: ExpenseClaimRow['status']) => {
    switch (status) {
        case 'settled':
            return 'pill pill--good';
        case 'approved':
        case 'partially_settled':
            return 'pill pill--info';
        case 'reversed':
            return 'pill pill--bad';
        default:
            return 'pill pill--warn';
    }
};

export function ReimbursementsPage() {
    const { hasPermission } = useAuth();
    const canCreate = hasPermission('reimbursements.create');
    const canApprove = hasPermission('reimbursements.approve');
    const canPay = hasPermission('reimbursements.pay');

    const [tab, setTab] = useState<'employee_reimbursement' | 'director_personal_payment' | 'audit'>(
        'employee_reimbursement'
    );

    const [claims, setClaims] = useState<ExpenseClaimRow[]>([]);
    const [summary, setSummary] = useState({
        open_employee_reimbursement_npr: '0.00',
        open_due_to_director_npr: '0.00',
        non_deductible_add_back_npr: '0.00',
        claimable_vat_npr: '0.00',
    });

    const [employees, setEmployees] = useState<Employee[]>([]);
    const [vendors, setVendors] = useState<Vendor[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [taxRates, setTaxRates] = useState<TaxRate[]>([]);
    const [tdsList, setTdsList] = useState<TdsCategory[]>([]);

    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // Create claim state
    const [employeeId, setEmployeeId] = useState('');
    const [directorName, setDirectorName] = useState('');
    const [directorPan, setDirectorPan] = useState('');
    const [directorFundSource, setDirectorFundSource] = useState<
        'personal_bank_transfer' | 'personal_card_or_wallet' | 'personal_cash'
    >('personal_bank_transfer');
    const [directorPaymentRef, setDirectorPaymentRef] = useState('');
    const [claimDate, setClaimDate] = useState(todayIso());
    const [title, setTitle] = useState('');
    const [notes, setNotes] = useState('');
    const [lines, setLines] = useState<ClaimLineForm[]>([emptyLine(todayIso())]);

    // Expanded claim & settlement drawer/panel
    const [expandedClaimId, setExpandedClaimId] = useState<number | null>(null);
    const [settlingClaim, setSettlingClaim] = useState<ExpenseClaimRow | null>(null);
    const [settleBankId, setSettleBankId] = useState('');
    const [settleDate, setSettleDate] = useState(todayIso());
    const [settleMethod, setSettleMethod] = useState<'bank_transfer' | 'cheque' | 'connectips' | 'cash'>('bank_transfer');
    const [settleRef, setSettleRef] = useState('');
    const [settleAmount, setSettleAmount] = useState('');
    const [settleNotes, setSettleNotes] = useState('');

    const load = () => {
        apiRequest<{ data: ExpenseClaimRow[]; summary: typeof summary }>('/expense-claims').then((r) => {
            setClaims(r.data);
            setSummary(r.summary);
        });
        apiRequest<{ data: Employee[] }>('/employees').then((r) => setEmployees(r.data));
        apiRequest<{ data: Vendor[] }>('/vendors').then((r) => setVendors(r.data));
        apiRequest<{ data: Account[] }>('/accounts').then((r) =>
            setAccounts(r.data.filter((a) => a.sub_type !== 'header' && (a.type === 'expense' || a.type === 'asset')))
        );
        apiRequest<{ data: BankAccount[] }>('/bank-accounts').then((r) =>
            setBanks(r.data.filter((b) => b.currency_code === 'NPR' && b.is_active))
        );
        apiRequest<{ data: TaxRate[] }>('/tax-rates').then((r) => setTaxRates(r.data));
        apiRequest<{ data: TdsCategory[] }>('/tds-categories').then((r) =>
            setTdsList(r.data.filter((t) => t.applies_to === 'vendor' || t.applies_to === 'both'))
        );
    };

    useEffect(() => {
        load();
    }, []);

    const activeClaimType = tab === 'director_personal_payment' ? 'director_personal_payment' : 'employee_reimbursement';

    const filteredClaims = useMemo(() => {
        if (tab === 'audit') return claims;
        return claims.filter((c) => c.claim_type === tab);
    }, [claims, tab]);

    const updateLine = (idx: number, patch: Partial<ClaimLineForm>) => {
        setLines((prev) => prev.map((row, i) => (i === idx ? { ...row, ...patch } : row)));
    };

    const getLineWarnings = (line: ClaimLineForm): { severity: 'warning' | 'error'; text: string }[] => {
        const warnings: { severity: 'warning' | 'error'; text: string }[] = [];
        const sub = Number(line.subtotal_npr || 0);
        const tr = taxRates.find((t) => String(t.id) === line.tax_rate_id);
        const vat = tr && tr.tax_type === 'vat_standard' ? (sub * Number(tr.rate)) / 100 : 0;
        const gross = sub + vat;

        if (gross > 2000 && !line.vendor_pan.trim()) {
            warnings.push({
                severity: 'error',
                text: 'ITA Sec 21(1)(d2): Expense > NPR 2,000 without Vendor PAN will be disallowed for tax deduction.',
            });
        }
        if (line.payment_method_by_claimant === 'cash' && gross > 25000 && !line.cash_exception_reason) {
            warnings.push({
                severity: 'error',
                text: 'ITA Sec 21(2): Cash > NPR 25,000 without a statutory exception is non-deductible.',
            });
        }
        if (line.invoice_type === 'abbreviated_tax_invoice' && gross > 10000) {
            warnings.push({
                severity: 'warning',
                text: 'VAT Rule 18: Abbreviated Tax Invoices are capped at NPR 10,000; Input VAT is non-claimable.',
            });
        }
        if (line.invoice_type === 'full_tax_invoice' && !line.buyer_pan_matches_company) {
            warnings.push({
                severity: 'warning',
                text: 'VAT Sec 17: Invoice not in Company PAN — Input VAT will be capitalized as non-claimable.',
            });
        }
        return warnings;
    };

    const submitClaim = async (e: React.FormEvent, approveImmediately: boolean) => {
        e.preventDefault();
        setError(null);
        setNotice(null);

        try {
            await apiRequest('/expense-claims', {
                method: 'POST',
                body: JSON.stringify({
                    claim_type: activeClaimType,
                    employee_id: employeeId ? Number(employeeId) : null,
                    claimant_name: activeClaimType === 'director_personal_payment' && !employeeId ? directorName : undefined,
                    claimant_pan: activeClaimType === 'director_personal_payment' && !employeeId ? directorPan || null : undefined,
                    claim_date: claimDate,
                    title,
                    director_fund_source: activeClaimType === 'director_personal_payment' ? directorFundSource : undefined,
                    director_payment_ref: activeClaimType === 'director_personal_payment' ? directorPaymentRef || null : undefined,
                    notes: notes || null,
                    approve_immediately: approveImmediately,
                    items: lines.map((l) => ({
                        expense_date: l.expense_date || claimDate,
                        expense_account_id: Number(l.expense_account_id),
                        vendor_id: l.vendor_id ? Number(l.vendor_id) : null,
                        vendor_name: l.vendor_name,
                        vendor_pan: l.vendor_pan || null,
                        vendor_invoice_no: l.vendor_invoice_no || null,
                        invoice_type: l.invoice_type,
                        buyer_pan_matches_company: l.buyer_pan_matches_company,
                        payment_method_by_claimant: l.payment_method_by_claimant,
                        cash_exception_reason: l.cash_exception_reason || null,
                        is_personal_expense: false,
                        description: l.description,
                        subtotal_npr: Number(l.subtotal_npr),
                        tax_rate_id: l.tax_rate_id ? Number(l.tax_rate_id) : null,
                        vat_claimability: l.invoice_type === 'full_tax_invoice' ? l.vat_claimability : 'none',
                        claimable_ratio: l.vat_claimability === 'partial' ? Number(l.claimable_ratio) : 1,
                        tds_category_id: l.tds_category_id ? Number(l.tds_category_id) : null,
                    })),
                }),
            });

            setTitle('');
            setNotes('');
            setDirectorPaymentRef('');
            setLines([emptyLine(claimDate)]);
            setNotice(approveImmediately ? 'Claim created, posted to GL, and queued for settlement.' : 'Draft claim saved.');
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save claim.');
        }
    };

    const approveClaim = async (claim: ExpenseClaimRow) => {
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/expense-claims/${claim.id}/approve`, { method: 'POST' });
            setNotice(`Approved & posted ${claim.claim_number} to General Ledger.`);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Approval failed.');
        }
    };

    const reverseClaim = async (claim: ExpenseClaimRow) => {
        const reason = window.prompt(`Reversal reason for ${claim.claim_number}:`);
        if (!reason) return;
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/expense-claims/${claim.id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: todayIso(), reason }),
            });
            setNotice(`Reversed ${claim.claim_number}.`);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Reversal failed.');
        }
    };

    const openSettlementForm = (claim: ExpenseClaimRow) => {
        const remaining = (Number(claim.net_reimbursable_npr) - Number(claim.settled_amount_npr)).toFixed(2);
        setSettlingClaim(claim);
        setSettleAmount(remaining);
        setSettleDate(todayIso());
        setSettleMethod('bank_transfer');
        setSettleRef('');
        setSettleNotes('');
        const defaultBank = banks.find((b) => !b.is_cash) ?? banks[0];
        setSettleBankId(defaultBank ? String(defaultBank.id) : '');
    };

    const submitSettlement = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!settlingClaim) return;
        setError(null);
        setNotice(null);
        try {
            const res = await apiRequest<{ data: unknown; compliance_warning?: string | null }>(
                `/expense-claims/${settlingClaim.id}/settle`,
                {
                    method: 'POST',
                    body: JSON.stringify({
                        bank_account_id: Number(settleBankId),
                        settlement_date: settleDate,
                        payment_method: settleMethod,
                        reference_no: settleRef || null,
                        amount_npr: Number(settleAmount),
                        notes: settleNotes || null,
                    }),
                }
            );
            setSettlingClaim(null);
            setNotice(
                res.compliance_warning
                    ? `Settlement posted. ${res.compliance_warning}`
                    : `Settlement posted for ${settlingClaim.claim_number}.`
            );
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Settlement failed.');
        }
    };

    const reverseSettlement = async (settlementId: number, settlementNumber: string) => {
        const reason = window.prompt(`Reversal reason for settlement ${settlementNumber}:`);
        if (!reason) return;
        setError(null);
        setNotice(null);
        try {
            await apiRequest(`/expense-claim-settlements/${settlementId}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: todayIso(), reason }),
            });
            setNotice(`Reversed settlement ${settlementNumber}.`);
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Settlement reversal failed.');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Expense Reimbursements & Director Payments"
                subtitle="Pvt. Ltd. IRD-compliant staff out-of-pocket claims (2340) and Due to Director business payments (2350)."
            />

            <div className="kpi-grid">
                <div className="kpi-tile kpi-tile--1">
                    <div className="kpi-tile__label">Open Staff Reimbursements (2340)</div>
                    <div className="kpi-tile__val font-mono">NPR {formatMoney(summary.open_employee_reimbursement_npr)}</div>
                </div>
                <div className="kpi-tile kpi-tile--2">
                    <div className="kpi-tile__label">Open Due to Director (2350)</div>
                    <div className="kpi-tile__val font-mono">NPR {formatMoney(summary.open_due_to_director_npr)}</div>
                </div>
                <div className="kpi-tile kpi-tile--3">
                    <div className="kpi-tile__label">Claimable Input VAT (Schedule 8)</div>
                    <div className="kpi-tile__val font-mono">NPR {formatMoney(summary.claimable_vat_npr)}</div>
                </div>
                <div className="kpi-tile kpi-tile--4">
                    <div className="kpi-tile__label">Sec 21 Non-Deductible Add-Back</div>
                    <div className="kpi-tile__val font-mono">NPR {formatMoney(summary.non_deductible_add_back_npr)}</div>
                </div>
            </div>

            <div className="alert alert--info text-xs leading-relaxed">
                <strong>Pvt. Ltd. IRD & Companies Act Guardrails:</strong> Loans/advances to directors or personal drawings are blocked
                under <strong>Companies Act 2063 Sec 101</strong> &amp; <strong>ITA 2058 Sec 21(1)(a)</strong>. Claimable 13% Input VAT
                requires a <strong>Full Tax Invoice in Company PAN</strong> (VAT Rule 17/18). Expenses &gt; <strong>NPR 2,000</strong>{' '}
                require Seller PAN (Sec 21(1)(d2)), and single cash payments &gt; <strong>NPR 25,000</strong> are disallowed unless a
                statutory exception applies (Sec 21(2)).
            </div>

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Reimbursement sections"
                items={[
                    {
                        key: 'employee_reimbursement',
                        label: 'Employee Reimbursements',
                        count: claims.filter((c) => c.claim_type === 'employee_reimbursement').length,
                    },
                    {
                        key: 'director_personal_payment',
                        label: 'Director Personal Payments',
                        count: claims.filter((c) => c.claim_type === 'director_personal_payment').length,
                    },
                    {
                        key: 'audit',
                        label: 'Settlements & Sec 21 Audit',
                        count: claims.reduce((acc, c) => acc + c.settlements.length, 0),
                    },
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}
            {notice && <div className="alert alert--good">{notice}</div>}

            {tab !== 'audit' && (
                <>
                    {canCreate && (
                        <form onSubmit={(e) => submitClaim(e, false)} className="card space-y-4">
                            <div className="chead mb-0">
                                <h2>
                                    {activeClaimType === 'employee_reimbursement'
                                        ? 'New Employee Expense Reimbursement Claim'
                                        : 'Record Director Personal Payment for Company Expense'}
                                </h2>
                                <p>
                                    {activeClaimType === 'employee_reimbursement'
                                        ? 'Actual documented business expenses paid out-of-pocket by an employee (tax-free under ITA Sec 8).'
                                        : 'Company business bills paid personally by a Director/Officer — posts to Due to Director (2350) with source-of-funds trail.'}
                                </p>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-4 gap-3 items-start">
                                {activeClaimType === 'employee_reimbursement' ? (
                                    <select
                                        required
                                        value={employeeId}
                                        onChange={(e) => setEmployeeId(e.target.value)}
                                        className="select"
                                    >
                                        <option value="">Select Employee</option>
                                        {employees.map((emp) => (
                                            <option key={emp.id} value={emp.id}>
                                                {emp.employee_code} — {emp.full_name}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <>
                                        <select
                                            value={employeeId}
                                            onChange={(e) => {
                                                setEmployeeId(e.target.value);
                                                const emp = employees.find((x) => String(x.id) === e.target.value);
                                                if (emp) {
                                                    setDirectorName(emp.full_name);
                                                    setDirectorPan(emp.pan_number ?? '');
                                                }
                                            }}
                                            className="select"
                                        >
                                            <option value="">External / Non-Payroll Director</option>
                                            {employees.map((emp) => (
                                                <option key={emp.id} value={emp.id}>
                                                    {emp.full_name} (Emp: {emp.employee_code})
                                                </option>
                                            ))}
                                        </select>
                                        <input
                                            required={!employeeId}
                                            placeholder="Director / Officer Name"
                                            value={directorName}
                                            onChange={(e) => setDirectorName(e.target.value)}
                                            className="input"
                                        />
                                        <input
                                            placeholder="Director PAN (Optional)"
                                            value={directorPan}
                                            onChange={(e) => setDirectorPan(e.target.value)}
                                            className="input font-mono"
                                        />
                                    </>
                                )}

                                <DualDateInput
                                    required
                                    value={claimDate}
                                    onChange={setClaimDate}
                                    ariaLabel="Claim date"
                                />

                                <input
                                    required
                                    placeholder="Claim / Voucher Purpose (e.g. Client site visit, Office internet)"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    className={`input ${activeClaimType === 'employee_reimbursement' ? 'md:col-span-2' : 'md:col-span-2'}`}
                                />

                                {activeClaimType === 'director_personal_payment' && (
                                    <>
                                        <select
                                            value={directorFundSource}
                                            onChange={(e) =>
                                                setDirectorFundSource(e.target.value as typeof directorFundSource)
                                            }
                                            className="select"
                                        >
                                            <option value="personal_bank_transfer">Personal Bank Transfer / ConnectIPS</option>
                                            <option value="personal_card_or_wallet">Personal Card / Digital Wallet</option>
                                            <option value="personal_cash">Personal Cash (IRD Source Scrutiny)</option>
                                        </select>
                                        <input
                                            placeholder="Personal Bank / Txn Ref #"
                                            value={directorPaymentRef}
                                            onChange={(e) => setDirectorPaymentRef(e.target.value)}
                                            className="input font-mono"
                                        />
                                    </>
                                )}
                            </div>

                            <div className="space-y-3">
                                {lines.map((line, idx) => {
                                    const warnings = getLineWarnings(line);
                                    return (
                                        <div
                                            key={idx}
                                            className="p-3 rounded-xl space-y-2.5"
                                            style={{ background: 'var(--card-2)', border: '1px solid var(--line)' }}
                                        >
                                            <div className="grid grid-cols-1 md:grid-cols-6 gap-2 items-start">
                                                <DualDateInput
                                                    size="sm"
                                                    value={line.expense_date}
                                                    onChange={(val) => updateLine(idx, { expense_date: val })}
                                                    ariaLabel={`Line ${idx + 1} expense date`}
                                                />
                                                <select
                                                    required
                                                    value={line.expense_account_id}
                                                    onChange={(e) => updateLine(idx, { expense_account_id: e.target.value })}
                                                    className="select select--sm"
                                                >
                                                    <option value="">Expense / Asset Account</option>
                                                    {accounts.map((a) => (
                                                        <option key={a.id} value={a.id}>
                                                            {a.code} — {a.name}
                                                        </option>
                                                    ))}
                                                </select>
                                                <select
                                                    value={line.vendor_id}
                                                    onChange={(e) => {
                                                        const v = vendors.find((x) => String(x.id) === e.target.value);
                                                        updateLine(idx, {
                                                            vendor_id: e.target.value,
                                                            vendor_name: v ? v.name : line.vendor_name,
                                                            vendor_pan: v?.pan_number ?? line.vendor_pan,
                                                            tds_category_id: v?.default_tds_category_id
                                                                ? String(v.default_tds_category_id)
                                                                : line.tds_category_id,
                                                        });
                                                    }}
                                                    className="select select--sm"
                                                >
                                                    <option value="">Ad-hoc Vendor / Payee</option>
                                                    {vendors.map((v) => (
                                                        <option key={v.id} value={v.id}>
                                                            {v.name} {v.pan_number ? `(PAN ${v.pan_number})` : ''}
                                                        </option>
                                                    ))}
                                                </select>
                                                <input
                                                    required
                                                    placeholder="Vendor / Shop Name"
                                                    value={line.vendor_name}
                                                    onChange={(e) => updateLine(idx, { vendor_name: e.target.value })}
                                                    className="input input--sm"
                                                />
                                                <input
                                                    placeholder="Vendor PAN (Req >2,000)"
                                                    value={line.vendor_pan}
                                                    onChange={(e) => updateLine(idx, { vendor_pan: e.target.value })}
                                                    className="input input--sm font-mono"
                                                />
                                                <input
                                                    placeholder="Bill / Tax Invoice #"
                                                    value={line.vendor_invoice_no}
                                                    onChange={(e) => updateLine(idx, { vendor_invoice_no: e.target.value })}
                                                    className="input input--sm font-mono"
                                                />
                                            </div>

                                            <div className="grid grid-cols-1 md:grid-cols-7 gap-2 items-center">
                                                <input
                                                    required
                                                    placeholder="Expense description"
                                                    value={line.description}
                                                    onChange={(e) => updateLine(idx, { description: e.target.value })}
                                                    className="input input--sm md:col-span-2"
                                                />
                                                <select
                                                    value={line.invoice_type}
                                                    onChange={(e) => {
                                                        const invType = e.target.value as ClaimLineForm['invoice_type'];
                                                        updateLine(idx, {
                                                            invoice_type: invType,
                                                            vat_claimability: invType === 'full_tax_invoice' ? 'full' : 'none',
                                                            tax_rate_id:
                                                                invType === 'pan_bill' || invType === 'no_bill'
                                                                    ? ''
                                                                    : line.tax_rate_id,
                                                        });
                                                    }}
                                                    className="select select--sm"
                                                >
                                                    <option value="full_tax_invoice">Full Tax Invoice (VAT)</option>
                                                    <option value="abbreviated_tax_invoice">Abbreviated Inv (&le;10k, No ITC)</option>
                                                    <option value="pan_bill">PAN Bill (No VAT)</option>
                                                    <option value="no_bill">No Bill / Receipt</option>
                                                </select>
                                                <select
                                                    value={line.payment_method_by_claimant}
                                                    onChange={(e) =>
                                                        updateLine(idx, {
                                                            payment_method_by_claimant: e.target
                                                                .value as ClaimLineForm['payment_method_by_claimant'],
                                                        })
                                                    }
                                                    className="select select--sm"
                                                >
                                                    <option value="bank_transfer">Paid via Bank / ConnectIPS</option>
                                                    <option value="card_wallet">Paid via Card / eSewa / Khalti</option>
                                                    <option value="cheque">Paid via Cheque</option>
                                                    <option value="cash">Paid in Cash (&le;25k limit)</option>
                                                </select>
                                                <input
                                                    required
                                                    type="number"
                                                    step="0.01"
                                                    min="0.01"
                                                    placeholder="Subtotal NPR"
                                                    value={line.subtotal_npr}
                                                    onChange={(e) => updateLine(idx, { subtotal_npr: e.target.value })}
                                                    className="input input--sm text-right font-mono"
                                                />
                                                <select
                                                    disabled={line.invoice_type === 'pan_bill' || line.invoice_type === 'no_bill'}
                                                    value={line.tax_rate_id}
                                                    onChange={(e) => updateLine(idx, { tax_rate_id: e.target.value })}
                                                    className="select select--sm"
                                                >
                                                    <option value="">No VAT (0%)</option>
                                                    {taxRates.map((tr) => (
                                                        <option key={tr.id} value={tr.id}>
                                                            {tr.name} ({tr.rate}%)
                                                        </option>
                                                    ))}
                                                </select>
                                                <div className="flex items-center gap-1">
                                                    <select
                                                        value={line.tds_category_id}
                                                        onChange={(e) => updateLine(idx, { tds_category_id: e.target.value })}
                                                        className="select select--sm flex-1"
                                                        title="Vendor TDS (Sec 88/89) if claimant paid a service/contract vendor"
                                                    >
                                                        <option value="">No Vendor TDS</option>
                                                        {tdsList.map((t) => (
                                                            <option key={t.id} value={t.id}>
                                                                {t.code} ({t.rate}%)
                                                            </option>
                                                        ))}
                                                    </select>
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

                                            <div className="flex flex-wrap items-center gap-4 text-xs">
                                                {line.invoice_type === 'full_tax_invoice' && (
                                                    <>
                                                        <label className="inline-flex items-center gap-1.5 font-medium">
                                                            <input
                                                                type="checkbox"
                                                                checked={line.buyer_pan_matches_company}
                                                                onChange={(e) =>
                                                                    updateLine(idx, {
                                                                        buyer_pan_matches_company: e.target.checked,
                                                                        vat_claimability: e.target.checked ? 'full' : 'none',
                                                                    })
                                                                }
                                                            />
                                                            Tax Invoice issued in Company Name &amp; PAN
                                                        </label>
                                                        {line.buyer_pan_matches_company && (
                                                            <select
                                                                value={line.vat_claimability}
                                                                onChange={(e) =>
                                                                    updateLine(idx, {
                                                                        vat_claimability: e.target.value as 'full' | 'partial' | 'none',
                                                                    })
                                                                }
                                                                className="select select--sm"
                                                            >
                                                                <option value="full">VAT Claimable 100%</option>
                                                                <option value="partial">VAT Partial Claim</option>
                                                                <option value="none">VAT Non-Claimable (0%)</option>
                                                            </select>
                                                        )}
                                                    </>
                                                )}

                                                {line.payment_method_by_claimant === 'cash' && (
                                                    <select
                                                        value={line.cash_exception_reason}
                                                        onChange={(e) => updateLine(idx, { cash_exception_reason: e.target.value })}
                                                        className="select select--sm"
                                                    >
                                                        <option value="">No Sec 21(2) Cash Exception</option>
                                                        <option value="gov_payment">Exception: Govt / Bank Payment</option>
                                                        <option value="primary_farmer">Exception: Primary Farmer Produce</option>
                                                        <option value="no_banking_area">Exception: Area Without Banking</option>
                                                        <option value="bank_holiday">Exception: Bank Holiday / Legal Cash</option>
                                                        <option value="direct_bank_deposit">Exception: Direct Deposit to Vendor Bank</option>
                                                    </select>
                                                )}
                                            </div>

                                            {warnings.length > 0 && (
                                                <div className="space-y-1">
                                                    {warnings.map((w, wi) => (
                                                        <div
                                                            key={wi}
                                                            className={`flex items-center gap-1.5 text-xs font-semibold ${
                                                                w.severity === 'error' ? 'text-rose-600' : 'text-amber-600'
                                                            }`}
                                                        >
                                                            <AlertTriangle className="w-3.5 h-3.5 shrink-0" />
                                                            <span>{w.text}</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}

                                <button
                                    type="button"
                                    onClick={() => setLines([...lines, emptyLine(claimDate)])}
                                    className="btn btn--sm btn--ghost"
                                >
                                    <Plus className="w-3.5 h-3.5" /> Add Expense Line
                                </button>
                            </div>

                            <input
                                placeholder="Additional audit notes / trip reference (optional)"
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                className="input w-full"
                            />

                            <div className="flex flex-wrap gap-2">
                                <button type="submit" className="btn">
                                    Save Draft
                                </button>
                                {canApprove && (
                                    <button
                                        type="button"
                                        onClick={(e) => submitClaim(e, true)}
                                        className="btn btn--primary"
                                    >
                                        Save &amp; Approve (Post GL)
                                    </button>
                                )}
                            </div>
                        </form>
                    )}

                    {settlingClaim && (
                        <form onSubmit={submitSettlement} className="card space-y-3" style={{ borderColor: 'var(--accent)' }}>
                            <div className="flex items-center justify-between">
                                <div className="chead mb-0">
                                    <h2>
                                        Settle {settlingClaim.claim_number} — {settlingClaim.claimant_name}
                                    </h2>
                                    <p>
                                        Remaining Payable: NPR{' '}
                                        {formatMoney(
                                            Number(settlingClaim.net_reimbursable_npr) -
                                                Number(settlingClaim.settled_amount_npr)
                                        )}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setSettlingClaim(null)}
                                    className="btn btn--sm btn--ghost"
                                >
                                    Cancel
                                </button>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-5 gap-3 items-start">
                                <select
                                    required
                                    value={settleBankId}
                                    onChange={(e) => setSettleBankId(e.target.value)}
                                    className="select"
                                >
                                    <option value="">Select NPR Bank / Cash</option>
                                    {banks.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.account_name} {b.is_cash ? '(Cash)' : ''}
                                        </option>
                                    ))}
                                </select>
                                <DualDateInput
                                    required
                                    value={settleDate}
                                    onChange={setSettleDate}
                                    ariaLabel="Settlement date"
                                />
                                <select
                                    value={settleMethod}
                                    onChange={(e) => setSettleMethod(e.target.value as typeof settleMethod)}
                                    className="select"
                                >
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="connectips">ConnectIPS</option>
                                    <option value="cheque">Account-Payee Cheque</option>
                                    <option value="cash">Cash</option>
                                </select>
                                <input
                                    placeholder="Cheque / Txn Ref #"
                                    value={settleRef}
                                    onChange={(e) => setSettleRef(e.target.value)}
                                    className="input font-mono"
                                />
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    value={settleAmount}
                                    onChange={(e) => setSettleAmount(e.target.value)}
                                    className="input text-right font-mono"
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <input
                                    placeholder="Settlement remarks (optional)"
                                    value={settleNotes}
                                    onChange={(e) => setSettleNotes(e.target.value)}
                                    className="input flex-1"
                                />
                                <button type="submit" className="btn btn--primary">
                                    Post Settlement
                                </button>
                            </div>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="card__head">
                            <div>
                                <h2>
                                    {activeClaimType === 'employee_reimbursement'
                                        ? 'Employee Reimbursement Claims'
                                        : 'Director Personal Payment Records (Due to Director)'}
                                </h2>
                                <p>Click a claim to inspect line-by-line IRD VAT, PAN, cash-limit, and TDS details.</p>
                            </div>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Claim #</th>
                                        <th>Claimant</th>
                                        <th className="hide-sm">Date (AD / BS)</th>
                                        <th className="r">Claimable VAT</th>
                                        <th className="r">Net Payable</th>
                                        <th className="r">Settled</th>
                                        <th>IRD Compliance</th>
                                        <th>Status</th>
                                        <th>Docs</th>
                                        <th className="r">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filteredClaims.map((c) => {
                                        const isExpanded = expandedClaimId === c.id;
                                        const remaining =
                                            Number(c.net_reimbursable_npr) - Number(c.settled_amount_npr);
                                        return (
                                            <React.Fragment key={c.id}>
                                                <tr>
                                                    <td className="m-main font-mono font-semibold">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setExpandedClaimId(isExpanded ? null : c.id)
                                                            }
                                                            className="hover:underline text-left"
                                                        >
                                                            {c.claim_number}
                                                        </button>
                                                        <div className="text-xs font-sans font-normal text-[var(--muted)]">
                                                            {c.title}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <div className="font-medium">{c.claimant_name}</div>
                                                        {c.director_fund_source && (
                                                            <div className="text-[11px] text-[var(--muted)]">
                                                                {c.director_fund_source.replace(/_/g, ' ')}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="hide-sm muted">
                                                        {c.claim_date} ({c.bs_date})
                                                    </td>
                                                    <td className="r font-mono">
                                                        {formatMoney(c.claimable_vat_amount_npr)}
                                                    </td>
                                                    <td className="r m-end bold font-mono">
                                                        {formatMoney(c.net_reimbursable_npr)}
                                                    </td>
                                                    <td className="r font-mono">
                                                        {formatMoney(c.settled_amount_npr)}
                                                    </td>
                                                    <td>
                                                        {c.has_ird_warnings ? (
                                                            <span className="pill pill--warn inline-flex items-center gap-1">
                                                                <ShieldAlert className="w-3 h-3" />
                                                                {c.ird_compliance_summary?.warning_count ?? 1} Flag(s)
                                                            </span>
                                                        ) : (
                                                            <span className="pill pill--good inline-flex items-center gap-1">
                                                                <CheckCircle2 className="w-3 h-3" /> Clean
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="m-tag">
                                                        <span className={statusBadge(c.status)}>{c.status}</span>
                                                    </td>
                                                    <td>
                                                        <AttachmentCell
                                                            entityType="expense_claim"
                                                            entityId={c.id}
                                                            attachments={c.attachments}
                                                            canUpload={canCreate}
                                                            onUploaded={load}
                                                        />
                                                    </td>
                                                    <td className="r m-act space-x-1">
                                                        {c.status === 'draft' && canApprove && (
                                                            <button
                                                                type="button"
                                                                onClick={() => approveClaim(c)}
                                                                className="btn btn--sm btn--primary"
                                                            >
                                                                Approve
                                                            </button>
                                                        )}
                                                        {(c.status === 'approved' || c.status === 'partially_settled') &&
                                                            canPay &&
                                                            remaining > 0 && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => openSettlementForm(c)}
                                                                    className="btn btn--sm btn--dark"
                                                                >
                                                                    Settle
                                                                </button>
                                                            )}
                                                        {c.status === 'approved' &&
                                                            Number(c.settled_amount_npr) === 0 &&
                                                            canApprove && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => reverseClaim(c)}
                                                                    className="btn btn--sm btn--danger"
                                                                >
                                                                    Reverse
                                                                </button>
                                                            )}
                                                    </td>
                                                </tr>
                                                {isExpanded && (
                                                    <tr>
                                                        <td colSpan={10} style={{ background: 'var(--card-2)' }}>
                                                            <div className="p-3 space-y-2 text-xs">
                                                                <div className="font-semibold">
                                                                    Expense Lines &amp; IRD Audit Breakdown
                                                                    {c.journal_entry ? ` · GL: ${c.journal_entry.entry_number}` : ''}
                                                                </div>
                                                                {c.items.map((it) => (
                                                                    <div
                                                                        key={it.id}
                                                                        className="p-2 rounded-lg flex flex-wrap justify-between gap-2"
                                                                        style={{ background: 'var(--card)' }}
                                                                    >
                                                                        <div>
                                                                            <div className="font-semibold">
                                                                                {it.description} — {it.vendor_name}{' '}
                                                                                {it.vendor_pan ? `(PAN ${it.vendor_pan})` : '(No PAN)'}
                                                                            </div>
                                                                            <div className="text-[var(--muted)]">
                                                                                {it.expense_date} ({it.bs_date}) ·{' '}
                                                                                {it.expense_account?.code} {it.expense_account?.name} ·{' '}
                                                                                {it.invoice_type.replace(/_/g, ' ')} · Paid via{' '}
                                                                                {it.payment_method_by_claimant.replace(/_/g, ' ')}
                                                                            </div>
                                                                            {it.ird_flags &&
                                                                                it.ird_flags.map((f, fi) => (
                                                                                    <div
                                                                                        key={fi}
                                                                                        className={`mt-1 font-semibold ${
                                                                                            f.severity === 'error'
                                                                                                ? 'text-rose-600'
                                                                                                : 'text-amber-600'
                                                                                        }`}
                                                                                    >
                                                                                        [{f.code}] {f.message}
                                                                                    </div>
                                                                                ))}
                                                                        </div>
                                                                        <div className="text-right font-mono">
                                                                            <div>Subtotal: {formatMoney(it.subtotal_npr)}</div>
                                                                            <div>
                                                                                VAT: {formatMoney(it.vat_amount_npr)} (Claimable:{' '}
                                                                                {formatMoney(it.claimable_vat_npr)})
                                                                            </div>
                                                                            {Number(it.tds_amount_npr) > 0 && (
                                                                                <div>TDS Withheld: {formatMoney(it.tds_amount_npr)}</div>
                                                                            )}
                                                                            <div className="font-bold">
                                                                                Net Payable: {formatMoney(it.net_reimbursable_npr)}
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        </td>
                                                    </tr>
                                                )}
                                            </React.Fragment>
                                        );
                                    })}
                                    {filteredClaims.length === 0 && (
                                        <tr>
                                            <td colSpan={10} className="text-center py-6 muted">
                                                No records yet.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'audit' && (
                <section className="card card--flush">
                    <div className="card__head">
                        <div>
                            <h2>Settlement History &amp; Sec 21 Compliance Register</h2>
                            <p>Bank/cash payouts for employee reimbursements and Due to Director settlements.</p>
                        </div>
                    </div>
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Settlement #</th>
                                    <th>Claim #</th>
                                    <th>Claimant</th>
                                    <th className="hide-sm">Date (AD / BS)</th>
                                    <th>Bank / Cash Account</th>
                                    <th>Method / Ref</th>
                                    <th className="r">Amount (NPR)</th>
                                    <th>Status</th>
                                    <th className="r">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {claims.flatMap((c) =>
                                    c.settlements.map((s) => (
                                        <tr key={s.id}>
                                            <td className="m-main font-mono font-semibold">{s.settlement_number}</td>
                                            <td className="font-mono">{c.claim_number}</td>
                                            <td>{c.claimant_name}</td>
                                            <td className="hide-sm muted">
                                                {s.settlement_date} ({s.bs_date})
                                            </td>
                                            <td>{s.bank_account?.account_name ?? '—'}</td>
                                            <td className="muted">
                                                {s.payment_method.replace(/_/g, ' ')} {s.reference_no ? `· ${s.reference_no}` : ''}
                                            </td>
                                            <td className="r m-end bold font-mono">{formatMoney(s.amount_npr)}</td>
                                            <td className="m-tag">
                                                <span className={s.status === 'posted' ? 'pill pill--good' : 'pill pill--bad'}>
                                                    {s.status}
                                                </span>
                                            </td>
                                            <td className="r m-act">
                                                {s.status === 'posted' && canPay && (
                                                    <button
                                                        type="button"
                                                        onClick={() => reverseSettlement(s.id, s.settlement_number)}
                                                        className="btn btn--sm btn--danger"
                                                    >
                                                        Reverse
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                                {claims.every((c) => c.settlements.length === 0) && (
                                    <tr>
                                        <td colSpan={9} className="text-center py-6 muted">
                                            No settlements posted yet.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
        </div>
    );
}
