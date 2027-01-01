import React, { useEffect, useState } from 'react';
import { Banknote, CheckCircle2, Eye, FileSpreadsheet, Landmark, Printer, RotateCcw, Upload } from 'lucide-react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { cashPaymentLimit } from '../lib/incomeTax';
import {
    BankAccount,
    EmploymentContract,
    FinalSettlementRow,
    FiscalPeriod,
    FiscalYear,
    PayrollDepositRow,
    PayrollItemRow,
    PayrollRunRow,
} from '../types';

export function PayrollPage() {
    const { company, hasPermission } = useAuth();
    const canManage = hasPermission('payroll.manage');
    const canApprove = hasPermission('payroll.approve');
    const canPay = hasPermission('payroll.pay');

    const [tab, setTab] = useState<'runs' | 'deposits' | 'settlements' | 'reports'>('runs');
    const [runs, setRuns] = useState<PayrollRunRow[]>([]);
    const [deposits, setDeposits] = useState<PayrollDepositRow[]>([]);
    const [settlements, setSettlements] = useState<FinalSettlementRow[]>([]);
    const [contracts, setContracts] = useState<EmploymentContract[]>([]);
    const [fiscalYears, setFiscalYears] = useState<FiscalYear[]>([]);
    const [periods, setPeriods] = useState<FiscalPeriod[]>([]);
    const [banks, setBanks] = useState<BankAccount[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [warning, setWarning] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [payslipData, setPayslipData] = useState<{ run: PayrollRunRow; item: PayrollItemRow } | null>(null);

    // Run generation state
    const [runForm, setRunForm] = useState({
        fiscal_period_id: '',
        run_date: new Date().toISOString().slice(0, 10),
        include_festival_allowance: false,
        notes: '',
        override_employee_id: '',
        override_amount_npr: '',
        override_employer_bears_tax: false,
    });

    // Tax snapshot modal
    const [snapshotItem, setSnapshotItem] = useState<PayrollItemRow | null>(null);

    // Salary payout modal
    const [payItemTarget, setPayItemTarget] = useState<PayrollItemRow | null>(null);
    const [payForm, setPayForm] = useState({
        bank_account_id: '',
        payment_date: new Date().toISOString().slice(0, 10),
        amount_npr: '',
        payment_method: 'bank_transfer',
        reference_no: '',
    });

    // Statutory deposit form
    const [depForm, setDepForm] = useState({
        bs_period: '',
        deposit_type: 'income_tax_tds',
        amount_npr: '',
        deposit_date: new Date().toISOString().slice(0, 10),
        bank_account_id: '',
        voucher_or_etds_ref: '',
        filing_reference: '',
    });

    // Final settlement form
    const [settleForm, setSettleForm] = useState({
        employment_contract_id: '',
        settlement_date: new Date().toISOString().slice(0, 10),
        leave_encashment_npr: '0',
        other_statutory_dues_npr: '0',
        bank_account_id: '',
        mark_contract_completed: true,
        notes: '',
    });

    // Section 9 reports
    const [reportType, setReportType] = useState<string>('employee-history');
    const [reportData, setReportData] = useState<Record<string, unknown> | null>(null);

    const loadAll = () => {
        const onErr = (err: unknown) => {
            setError(err instanceof ApiError ? err.message : 'Failed to load payroll data');
        };
        apiRequest<{ data: PayrollRunRow[] }>('/payroll-runs').then((r) => setRuns(r.data)).catch(onErr);
        apiRequest<{ data: PayrollDepositRow[] }>('/payroll-deposits').then((r) => setDeposits(r.data)).catch(onErr);
        apiRequest<{ data: FinalSettlementRow[] }>('/final-settlements').then((r) => setSettlements(r.data)).catch(onErr);
        apiRequest<{ data: EmploymentContract[] }>('/employment-contracts').then((r) => setContracts(r.data)).catch(onErr);
        apiRequest<{ data: BankAccount[] }>('/bank-accounts')
            .then((r) => {
                const nprBanks = r.data.filter((b) => b.currency_code === 'NPR');
                setBanks(nprBanks);
                if (nprBanks[0]) {
                    setPayForm((p) => ({ ...p, bank_account_id: p.bank_account_id || String(nprBanks[0].id) }));
                    setDepForm((d) => ({ ...d, bank_account_id: d.bank_account_id || String(nprBanks[0].id) }));
                }
            })
            .catch(onErr);
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years')
            .then((r) => {
                setFiscalYears(r.data);
                const active = r.data.find((f) => f.is_active) ?? r.data[0];
                if (active?.periods) {
                    setPeriods(active.periods);
                    const firstOpen = active.periods.find((p) => !p.is_closed) ?? active.periods[0];
                    if (firstOpen) {
                        setRunForm((f) => ({ ...f, fiscal_period_id: f.fiscal_period_id || String(firstOpen.id) }));
                        setDepForm((d) => ({ ...d, bs_period: d.bs_period || firstOpen.period_code }));
                    }
                }
            })
            .catch(onErr);
    };

    useEffect(() => {
        loadAll();
    }, []);

    useEffect(() => {
        if (tab === 'reports') {
            apiRequest<{ data: Record<string, unknown> }>(`/payroll-reports/${reportType}`)
                .then((r) => setReportData(r.data))
                .catch((err) => setError(err instanceof ApiError ? err.message : 'Failed to load report'));
        }
    }, [tab, reportType]);

    const generateRun = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            const payload: Record<string, unknown> = {
                fiscal_period_id: Number(runForm.fiscal_period_id),
                run_date: runForm.run_date,
                include_festival_allowance: runForm.include_festival_allowance,
                notes: runForm.notes || null,
            };

            if (runForm.override_employee_id && runForm.override_amount_npr) {
                payload.employee_ids = [Number(runForm.override_employee_id)];
                payload.custom_amounts = [
                    {
                        employee_id: Number(runForm.override_employee_id),
                        amount_npr: Number(runForm.override_amount_npr),
                        employer_bears_tax: runForm.override_employer_bears_tax,
                    },
                ];
            }

            await apiRequest('/payroll-runs', {
                method: 'POST',
                body: JSON.stringify(payload),
            });
            setMessage('Draft payroll run generated with annualized tax calculations.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to generate payroll run');
        }
    };

    const reversePayment = async (paymentId: number, paymentNumber: string) => {
        const reason = window.prompt(`Reason to reverse payment ${paymentNumber}:`);
        if (!reason) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/payroll-payments/${paymentId}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: new Date().toISOString().slice(0, 10), reason }),
            });
            setMessage(`Payment ${paymentNumber} reversed.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Payment reversal failed');
        }
    };

    const approveRun = async (runId: number) => {
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/payroll-runs/${runId}/approve`, { method: 'POST' });
            setMessage('Payroll run approved and accounting journal entry posted.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Approval failed');
        }
    };

    const reverseRun = async (run: PayrollRunRow) => {
        const reason = window.prompt(`Reason to reverse ${run.payroll_number}:`);
        if (!reason) return;
        setError(null);
        try {
            await apiRequest(`/payroll-runs/${run.id}/reverse`, {
                method: 'POST',
                body: JSON.stringify({ reversal_date: new Date().toISOString().slice(0, 10), reason }),
            });
            setMessage(`Payroll run ${run.payroll_number} reversed.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Reversal failed');
        }
    };

    const openPayModal = (item: PayrollItemRow) => {
        setPayItemTarget(item);
        setPayForm((p) => ({
            ...p,
            amount_npr: String(Number(item.outstanding_amount_npr)),
            reference_no: '',
        }));
    };

    const submitPayItem = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!payItemTarget) return;
        setError(null);
        setWarning(null);
        try {
            const res = await apiRequest<{ compliance_warning?: string | null }>(`/payroll-items/${payItemTarget.id}/pay`, {
                method: 'POST',
                body: JSON.stringify({
                    ...payForm,
                    bank_account_id: Number(payForm.bank_account_id),
                    amount_npr: Number(payForm.amount_npr),
                }),
            });
            setPayItemTarget(null);
            if (res.compliance_warning) {
                setWarning(res.compliance_warning);
            }
            setMessage('Salary disbursement posted to accounting.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Salary payment failed');
        }
    };

    const submitDeposit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/payroll-deposits', {
                method: 'POST',
                body: JSON.stringify({
                    ...depForm,
                    bank_account_id: Number(depForm.bank_account_id),
                    amount_npr: Number(depForm.amount_npr),
                }),
            });
            setDepForm((d) => ({ ...d, amount_npr: '', voucher_or_etds_ref: '', filing_reference: '' }));
            setMessage('Statutory deposit (e-TDS / SSF) posted.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to record statutory deposit');
        }
    };

    const uploadDepositProof = async (depositId: number, file: File | undefined) => {
        if (!file) return;
        const fd = new FormData();
        fd.append('type', 'payroll_statutory_deposit');
        fd.append('id', String(depositId));
        fd.append('file', file);
        try {
            await apiRequest('/attachments', { method: 'POST', body: fd });
            setMessage(`Uploaded voucher ${file.name}.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Upload failed');
        }
    };

    const submitSettlement = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/final-settlements', {
                method: 'POST',
                body: JSON.stringify({
                    ...settleForm,
                    employment_contract_id: Number(settleForm.employment_contract_id),
                    leave_encashment_npr: Number(settleForm.leave_encashment_npr || 0),
                    other_statutory_dues_npr: Number(settleForm.other_statutory_dues_npr || 0),
                    bank_account_id: settleForm.bank_account_id ? Number(settleForm.bank_account_id) : null,
                    final_payment_date: settleForm.bank_account_id ? settleForm.settlement_date : null,
                }),
            });
            setMessage('Final Settlement generated and posted.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to generate Final Settlement');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Payroll, Statutory Deposits & Final Settlements"
                subtitle="Annualized IRD employment tax, SSF/PF accruals, Salary Payable disbursements, e-TDS deposits, contract-end settlements, and Section 9 reports."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Payroll management tabs"
                items={[
                    { key: 'runs', label: 'Monthly Payroll Runs', count: runs.length },
                    { key: 'deposits', label: 'e-TDS & SSF Deposits', count: deposits.length },
                    { key: 'settlements', label: 'Final Settlements', count: settlements.length },
                    { key: 'reports', label: 'Payroll Reports (8)' },
                ]}
            />

            {warning && <div className="alert alert--warn">{warning}</div>}
            {error && <div className="alert alert--bad">{error}</div>}
            {message && <div className="alert alert--good">{message}</div>}

            {tab === 'runs' && (
                <>
                    {canManage && (
                        <form onSubmit={generateRun} className="card space-y-4">
                            <div className="chead mb-0">
                                <h2>Generate Monthly Payroll Run</h2>
                                <p>Calculates salary, 1.5x OT from approved attendance, SSF/PF, and FY-configured annualized income tax for all active contracts.</p>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-4 gap-3 items-start">
                                <div>
                                    <label className="field-label">BS Month Period *</label>
                                    <select
                                        required
                                        value={runForm.fiscal_period_id}
                                        onChange={(e) => setRunForm({ ...runForm, fiscal_period_id: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Select BS Month Period...</option>
                                        {periods.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.period_code} ({p.month_name})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Payroll Run Date *</label>
                                    <DualDateInput value={runForm.run_date} onChange={(v) => setRunForm({ ...runForm, run_date: v })} />
                                </div>
                                <div>
                                    <label className="field-label">Run Notes</label>
                                    <input
                                        placeholder="Optional notes for this payroll run"
                                        value={runForm.notes}
                                        onChange={(e) => setRunForm({ ...runForm, notes: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div className="md:pt-6">
                                    <label className="flex items-center gap-2 text-[13px] pt-2">
                                        <input
                                            type="checkbox"
                                            checked={runForm.include_festival_allowance}
                                            onChange={(e) => setRunForm({ ...runForm, include_festival_allowance: e.target.checked })}
                                        />
                                        <span>Include Dashain/Festival Allowance</span>
                                    </label>
                                </div>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3 items-start pt-2 border-t border-[var(--line)]">
                                <div>
                                    <label className="field-label">Employee Scope / Override</label>
                                    <select
                                        value={runForm.override_employee_id}
                                        onChange={(e) => {
                                            const empId = e.target.value;
                                            const match = contracts.find((c) => String(c.employee_id) === empId && c.status === 'active');
                                            setRunForm({
                                                ...runForm,
                                                override_employee_id: empId,
                                                override_employer_bears_tax: Boolean(match?.employer_bears_tax),
                                            });
                                        }}
                                        className="select"
                                    >
                                        <option value="">All Active Employees (Contract Default)</option>
                                        {contracts
                                            .filter((c) => c.status === 'active')
                                            .map((c) => (
                                                <option key={c.id} value={c.employee_id}>
                                                    Only {c.employee?.full_name} ({c.contract_number})
                                                </option>
                                            ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Override Month Amount (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="Optional amount, e.g. 19500 (0 if unpaid)"
                                        value={runForm.override_amount_npr}
                                        onChange={(e) => setRunForm({ ...runForm, override_amount_npr: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div className="md:pt-6">
                                    <label className="flex items-center gap-2 text-[13px] pt-2">
                                        <input
                                            type="checkbox"
                                            checked={runForm.override_employer_bears_tax}
                                            onChange={(e) => setRunForm({ ...runForm, override_employer_bears_tax: e.target.checked })}
                                        />
                                        <span>Company Bears Tax (Gross-Up: Net ÷ (1 - rate))</span>
                                    </label>
                                </div>
                            </div>
                            <button type="submit" className="btn btn--primary">
                                Generate Draft Payroll
                            </button>
                        </form>
                    )}

                    <div className="space-y-4">
                        {runs.map((run) => (
                            <section key={run.id} className="card card--flush">
                                <div className="p-4 border-b border-[var(--line)] flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span className="bold font-mono text-[15px]">{run.payroll_number}</span>
                                            <span className="muted font-mono text-[13px]">Period {run.bs_period} · {run.bs_date}</span>
                                            <span
                                                className={`pill ${
                                                    run.status === 'paid'
                                                        ? 'pill--good'
                                                        : run.status === 'draft'
                                                        ? 'pill--warn'
                                                        : run.status === 'reversed'
                                                        ? 'pill--bad'
                                                        : 'pill--neutral'
                                                }`}
                                            >
                                                {run.status}
                                            </span>
                                        </div>
                                        <div className="text-[12.5px] muted mt-1 font-mono">
                                            Gross: {formatMoney(run.total_gross_npr)} · Tax/TDS: {formatMoney(run.total_tax_deducted_npr)} · Net Payable:{' '}
                                            {formatMoney(run.total_net_payable_npr)} · Paid: {formatMoney(run.total_paid_npr)}
                                            {run.journal_entry && ` · JE ${run.journal_entry.entry_number}`}
                                        </div>
                                    </div>
                                    <div className="flex gap-2">
                                        {canApprove && run.status === 'draft' && (
                                            <button type="button" onClick={() => approveRun(run.id)} className="btn btn--sm btn--primary">
                                                <CheckCircle2 className="w-3.5 h-3.5" /> Approve & Post JE
                                            </button>
                                        )}
                                        {canApprove && run.status === 'approved' && Number(run.total_paid_npr) === 0 && (
                                            <button type="button" onClick={() => reverseRun(run)} className="btn btn--sm">
                                                <RotateCcw className="w-3.5 h-3.5" /> Reverse
                                            </button>
                                        )}
                                    </div>
                                </div>

                                <div className="table-wrap">
                                    <table className="table table--stack">
                                        <thead>
                                            <tr>
                                                <th>Employee</th>
                                                <th className="r">Gross</th>
                                                <th className="r">Emp SSF/PF</th>
                                                <th className="r">Tax / TDS</th>
                                                <th className="r">Net Payable</th>
                                                <th className="r">Paid / Outstanding</th>
                                                <th className="r">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {run.items?.map((item) => (
                                                <tr key={item.id}>
                                                    <td>
                                                        <div className="bold">
                                                            {item.employee?.full_name}
                                                            {item.employer_bears_tax && (
                                                                <span className="pill pill--good ml-2 text-[10.5px]">Employer Bears Tax</span>
                                                            )}
                                                        </div>
                                                        <div className="muted text-[12px] font-mono">
                                                            {item.contract?.contract_number} · {item.regular_hours_worked}h reg
                                                            {Number(item.overtime_hours_worked) > 0 ? ` + ${item.overtime_hours_worked}h OT` : ''}
                                                        </div>
                                                        {item.payments && item.payments.filter((p) => p.status !== 'reversed').length > 0 && (
                                                            <div className="mt-1 space-y-0.5 text-[11.5px]">
                                                                {item.payments
                                                                    .filter((p) => p.status !== 'reversed')
                                                                    .map((p) => (
                                                                        <div key={p.id} className="flex items-center gap-2 muted font-mono">
                                                                            <span>
                                                                                {p.payment_number}: {formatMoney(p.amount_npr)}
                                                                            </span>
                                                                            {canPay && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => reversePayment(p.id, p.payment_number)}
                                                                                    className="underline text-[11px]"
                                                                                >
                                                                                    Reverse
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                    ))}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="r font-mono">{formatMoney(item.gross_salary_npr)}</td>
                                                    <td className="r font-mono muted">
                                                        {formatMoney(Number(item.employee_ssf_npr) + Number(item.employee_pf_npr))}
                                                    </td>
                                                    <td className="r font-mono">
                                                        <button
                                                            type="button"
                                                            onClick={() => setSnapshotItem(item)}
                                                            className="underline inline-flex items-center gap-1"
                                                            title="Inspect Annualized Tax Calculation"
                                                        >
                                                            {formatMoney(item.income_tax_tds_npr)} <Eye className="w-3 h-3" />
                                                        </button>
                                                    </td>
                                                    <td className="r font-mono bold">{formatMoney(item.net_salary_payable_npr)}</td>
                                                    <td className="r font-mono text-[12.5px]">
                                                        <div>Paid: {formatMoney(item.paid_amount_npr)}</div>
                                                        <div className="muted">Due: {formatMoney(item.outstanding_amount_npr)}</div>
                                                    </td>
                                                    <td className="r">
                                                        <div className="flex justify-end gap-1.5 flex-wrap">
                                                            <button
                                                                type="button"
                                                                onClick={() => setPayslipData({ run, item })}
                                                                className="btn btn--sm"
                                                                title="Print Salary Slip & Tax Certificate"
                                                            >
                                                                <Printer className="w-3.5 h-3.5" /> Payslip
                                                            </button>
                                                            {canPay &&
                                                                (run.status === 'approved' || run.status === 'partially_paid') &&
                                                                Number(item.outstanding_amount_npr) > 0 && (
                                                                    <button type="button" onClick={() => openPayModal(item)} className="btn btn--sm btn--primary">
                                                                        <Banknote className="w-3.5 h-3.5" /> Pay Salary
                                                                    </button>
                                                                )}
                                                        </div>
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
            )}

            {tab === 'deposits' && (
                <>
                    {canPay && (
                        <form onSubmit={submitDeposit} className="card space-y-4">
                            <div className="chead mb-0">
                                <h2>Deposit Salary e-TDS or SSF / PF</h2>
                                <p>Clears Employee Tax Deduction Payable (2310), SSF Payable (2320), or Gratuity/PF Payable (2330) against Bank.</p>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-6 gap-3 items-start">
                                <div>
                                    <label className="field-label">BS Period *</label>
                                    <select
                                        required
                                        value={depForm.bs_period}
                                        onChange={(e) => setDepForm({ ...depForm, bs_period: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Select BS period...</option>
                                        {fiscalYears.flatMap((fy) => fy.periods ?? []).map((p) => (
                                            <option key={p.id} value={p.period_code}>
                                                {p.period_code} ({p.month_name})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Deposit Type *</label>
                                    <select
                                        value={depForm.deposit_type}
                                        onChange={(e) => setDepForm({ ...depForm, deposit_type: e.target.value })}
                                        className="select"
                                    >
                                        <option value="income_tax_tds">IRD Salary Tax / e-TDS (2310)</option>
                                        <option value="ssf">SSF Contribution (2320)</option>
                                        <option value="pf_gratuity">PF / Gratuity (2330)</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Deposit Amount (NPR) *</label>
                                    <input
                                        required
                                        type="number"
                                        step="0.01"
                                        placeholder="e.g. 5000.00"
                                        value={depForm.amount_npr}
                                        onChange={(e) => setDepForm({ ...depForm, amount_npr: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Deposit Date *</label>
                                    <DualDateInput value={depForm.deposit_date} onChange={(v) => setDepForm({ ...depForm, deposit_date: v })} />
                                </div>
                                <div>
                                    <label className="field-label">Bank Account *</label>
                                    <select
                                        required
                                        value={depForm.bank_account_id}
                                        onChange={(e) => setDepForm({ ...depForm, bank_account_id: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Select bank account...</option>
                                        {banks.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                {b.account_name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Voucher / e-TDS Ref *</label>
                                    <input
                                        required
                                        placeholder="e.g. ETDS-2083-01-0012"
                                        value={depForm.voucher_or_etds_ref}
                                        onChange={(e) => setDepForm({ ...depForm, voucher_or_etds_ref: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                            </div>
                            <button type="submit" className="btn btn--primary">
                                <Landmark className="w-4 h-4" /> Post Statutory Deposit
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Date (BS)</th>
                                        <th>Period</th>
                                        <th>Type</th>
                                        <th>Voucher / e-TDS Ref</th>
                                        <th className="r">Amount NPR</th>
                                        <th className="r">Proof</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {deposits.map((d) => (
                                        <tr key={d.id}>
                                            <td className="font-mono text-[12.5px]">
                                                {d.deposit_date} ({d.bs_date})
                                            </td>
                                            <td className="font-mono">{d.bs_period}</td>
                                            <td>
                                                <span className="pill pill--neutral">{d.deposit_type.replaceAll('_', ' ')}</span>
                                            </td>
                                            <td className="font-mono">
                                                {d.voucher_or_etds_ref}
                                                {d.journal_entry && <div className="muted text-[11.5px]">JE {d.journal_entry.entry_number}</div>}
                                            </td>
                                            <td className="r font-mono bold">{formatMoney(d.amount_npr)}</td>
                                            <td className="r">
                                                {canPay && (
                                                    <label className="btn btn--sm cursor-pointer">
                                                        <Upload className="w-3.5 h-3.5" /> Attach Voucher
                                                        <input
                                                            type="file"
                                                            className="hidden"
                                                            onChange={(e) => uploadDepositProof(d.id, e.target.files?.[0])}
                                                        />
                                                    </label>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'settlements' && (
                <>
                    {canApprove && (
                        <form onSubmit={submitSettlement} className="card space-y-4">
                            <div className="chead mb-0">
                                <h2>Generate Contract-End Final Settlement</h2>
                                <p>Aggregates total earned, paid, unpaid salary, deducted tax, SSF, and pro-rata festival allowance (Basic × Months / 12). Salary tax is withheld on the festival allowance and leave encashment. Approve payroll for every month of employment first. After the settlement, that payroll can no longer be reversed.</p>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-5 gap-3 items-start">
                                <div className="md:col-span-2">
                                    <label className="field-label">Employment Contract *</label>
                                    <select
                                        required
                                        value={settleForm.employment_contract_id}
                                        onChange={(e) => setSettleForm({ ...settleForm, employment_contract_id: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Select contract to settle...</option>
                                        {contracts.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.contract_number} — {c.employee?.full_name} ({c.status})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Settlement Date *</label>
                                    <DualDateInput value={settleForm.settlement_date} onChange={(v) => setSettleForm({ ...settleForm, settlement_date: v })} />
                                </div>
                                <div>
                                    <label className="field-label">Leave Encashment (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="e.g. 0.00"
                                        value={settleForm.leave_encashment_npr}
                                        onChange={(e) => setSettleForm({ ...settleForm, leave_encashment_npr: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Settlement Payment Mode</label>
                                    <select
                                        value={settleForm.bank_account_id}
                                        onChange={(e) => setSettleForm({ ...settleForm, bank_account_id: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Accrue Only (Pay Later)</option>
                                        {banks.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                Settle & Pay via {b.account_name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                            <label className="flex items-center gap-2 text-[13px]">
                                <input
                                    type="checkbox"
                                    checked={settleForm.mark_contract_completed}
                                    onChange={(e) => setSettleForm({ ...settleForm, mark_contract_completed: e.target.checked })}
                                />
                                <span>Mark contract & employee status as Completed</span>
                            </label>
                            <button type="submit" className="btn btn--primary">
                                Generate Final Settlement
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Settlement # & Employee</th>
                                        <th className="r">Earned / Paid</th>
                                        <th className="r">Tax Deducted</th>
                                        <th className="r">Pro-rata Festival</th>
                                        <th className="r">Final Payable</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {settlements.map((s) => (
                                        <tr key={s.id}>
                                            <td>
                                                <div className="bold font-mono">{s.settlement_number}</div>
                                                <div className="muted text-[12.5px]">
                                                    {s.employee?.full_name} · {s.contract?.contract_number}
                                                </div>
                                            </td>
                                            <td className="r font-mono text-[12.5px]">
                                                <div>Earned: {formatMoney(s.total_salary_earned_npr)}</div>
                                                <div className="muted">Paid: {formatMoney(s.total_salary_paid_npr)}</div>
                                            </td>
                                            <td className="r font-mono text-[12.5px]">
                                                <div>{formatMoney(s.total_tax_deducted_npr)}</div>
                                                <div className="muted">On benefits: {formatMoney(s.benefits_tax_npr)}</div>
                                            </td>
                                            <td className="r font-mono">{formatMoney(s.festival_allowance_due_npr)}</td>
                                            <td className="r font-mono bold">{formatMoney(s.final_payable_amount_npr)}</td>
                                            <td>
                                                <span className={`pill ${s.status === 'paid' ? 'pill--good' : 'pill--warn'}`}>{s.status}</span>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'reports' && (
                <div className="space-y-4">
                    <div className="card flex flex-wrap gap-2 items-center">
                        <FileSpreadsheet className="w-4 h-4 muted" />
                        {[
                            ['employee-history', 'Employee Payroll History'],
                            ['monthly-expenses', 'Monthly Salary Expenses'],
                            ['attendance-hours', 'Attendance & Hours'],
                            ['tax-deposits', 'Tax & e-TDS Reconciliation'],
                            ['ssf-contributions', 'SSF Contributions'],
                            ['festival-benefits', 'Festival & Benefits'],
                            ['outstanding-salaries', 'Outstanding Salaries'],
                            ['contract-expiry', 'Contract Expiry & Status'],
                        ].map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setReportType(key)}
                                className={`btn btn--sm ${reportType === key ? 'btn--primary' : ''}`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    <section className="card">
                        <h3 className="text-[15px] font-semibold mb-3 capitalize">{reportType.replaceAll('-', ' ')} Report</h3>
                        <pre className="text-[12px] font-mono overflow-x-auto bg-[var(--bg-2)] p-3 rounded-[var(--r-sm)] max-h-[520px]">
                            {JSON.stringify(reportData, null, 2)}
                        </pre>
                    </section>
                </div>
            )}

            {/* Tax Calculation Snapshot Modal */}
            {snapshotItem && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <div className="card max-w-xl w-full space-y-4">
                        <div className="flex items-center justify-between">
                            <h3 className="text-[16px] font-semibold">
                                Annualized Tax Snapshot — {snapshotItem.employee?.full_name}
                            </h3>
                            <button type="button" onClick={() => setSnapshotItem(null)} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                        <pre className="text-[12px] font-mono bg-[var(--bg-2)] p-3 rounded-[var(--r-sm)] overflow-x-auto max-h-96">
                            {JSON.stringify(snapshotItem.tax_calculation_snapshot, null, 2)}
                        </pre>
                    </div>
                </div>
            )}

            {/* Pay Salary Modal */}
            {payItemTarget && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <form onSubmit={submitPayItem} className="card max-w-md w-full space-y-4">
                        <div className="flex items-center justify-between">
                            <h3 className="text-[16px] font-semibold">Disburse Salary — {payItemTarget.employee?.full_name}</h3>
                            <button type="button" onClick={() => setPayItemTarget(null)} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                        <div className="space-y-3">
                            <div>
                                <label className="field-label">Paying Bank / Cash Account *</label>
                                <select
                                    required
                                    value={payForm.bank_account_id}
                                    onChange={(e) => setPayForm({ ...payForm, bank_account_id: e.target.value })}
                                    className="select"
                                >
                                    <option value="">Select paying account...</option>
                                    {banks.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.account_name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="field-label">Payment Date *</label>
                                <DualDateInput value={payForm.payment_date} onChange={(v) => setPayForm({ ...payForm, payment_date: v })} />
                            </div>
                            <div>
                                <label className="field-label">Amount (NPR) *</label>
                                <input
                                    required
                                    type="number"
                                    step="0.01"
                                    placeholder="e.g. 25000.00"
                                    value={payForm.amount_npr}
                                    onChange={(e) => setPayForm({ ...payForm, amount_npr: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                            <div>
                                <label className="field-label">Payment Method *</label>
                                <select
                                    value={payForm.payment_method}
                                    onChange={(e) => setPayForm({ ...payForm, payment_method: e.target.value })}
                                    className="select"
                                >
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="connectips">ConnectIPS</option>
                                    <option value="cheque">Cheque</option>
                                    <option value="cash">Cash</option>
                                </select>
                            </div>
                            <div>
                                <label className="field-label">Bank Transfer / Cheque Ref No.</label>
                                <input
                                    placeholder="e.g. IPS-998812 or CHQ-00142"
                                    value={payForm.reference_no}
                                    onChange={(e) => setPayForm({ ...payForm, reference_no: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                            {(payForm.payment_method === 'cash' || banks.find((b) => String(b.id) === payForm.bank_account_id)?.is_cash) &&
                                Number(payForm.amount_npr) > cashPaymentLimit(payForm.payment_date) && (
                                    <div className="alert alert--warn text-[12px]">
                                        IRD Sec 21 Warning: Cash salary payout above NPR{' '}
                                        {cashPaymentLimit(payForm.payment_date).toLocaleString('en-US')} may be disallowed for income tax deduction.
                                    </div>
                                )}
                        </div>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setPayItemTarget(null)} className="btn">
                                Cancel
                            </button>
                            <button type="submit" className="btn btn--primary">
                                Post Payment
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Printable Salary Payslip & TDS Certificate Modal */}
            {payslipData && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50 overflow-y-auto">
                    <div className="card max-w-xl w-full space-y-4">
                        <div className="flex items-start justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <div className="text-[11px] uppercase muted">
                                    {company?.legal_name ?? company?.company_name}
                                    {company?.pan_number && ` · PAN ${company.pan_number}`} · Salary Statement
                                </div>
                                <h3 className="text-[17px] font-bold">
                                    Payslip & Tax Certificate — {payslipData.run.bs_period} ({payslipData.run.payroll_number})
                                </h3>
                            </div>
                            <div className="flex gap-2 no-print">
                                <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                                    <Printer className="w-3.5 h-3.5" /> Print / PDF
                                </button>
                                <button type="button" onClick={() => setPayslipData(null)} className="btn btn--sm">
                                    Close
                                </button>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3 text-[13px]">
                            <div><strong>Employee:</strong> {payslipData.item.employee?.full_name} ({payslipData.item.employee?.employee_code})</div>
                            <div><strong>PAN:</strong> <span className="font-mono">{payslipData.item.employee?.pan_number || 'N/A'}</span></div>
                            <div><strong>Contract:</strong> <span className="font-mono">{payslipData.item.contract?.contract_number}</span></div>
                            <div><strong>Pay Date (BS):</strong> <span className="font-mono">{payslipData.run.bs_date}</span></div>
                            <div><strong>Bank Account:</strong> {payslipData.item.employee?.bank_name} ({payslipData.item.employee?.bank_account_number})</div>
                            <div><strong>Hours Logged:</strong> <span className="font-mono">{payslipData.item.regular_hours_worked}h</span></div>
                        </div>
                        <div className="divide-y text-[13px] font-mono" style={{ borderColor: 'var(--line)' }}>
                            <div className="py-2 flex justify-between"><span>Basic Salary</span><span>{formatMoney(payslipData.item.basic_salary_npr)}</span></div>
                            <div className="py-2 flex justify-between"><span>Allowances + OT + Festival</span><span>{formatMoney(Number(payslipData.item.allowance_npr) + Number(payslipData.item.overtime_pay_npr) + Number(payslipData.item.festival_allowance_npr))}</span></div>
                            <div className="py-2 flex justify-between bold"><span>Gross Remuneration</span><span>{formatMoney(payslipData.item.gross_salary_npr)}</span></div>
                            <div className="py-2 flex justify-between muted"><span>Employee SSF / PF</span><span>{formatMoney(Number(payslipData.item.employee_ssf_npr) + Number(payslipData.item.employee_pf_npr))}</span></div>
                            <div className="py-2 flex justify-between"><span>Income Tax / 1% SST Withheld {payslipData.item.employer_bears_tax ? '(Borne by Employer)' : ''}</span><span>{formatMoney(payslipData.item.income_tax_tds_npr)}</span></div>
                            <div className="py-2 flex justify-between bold text-[14px]"><span>Net Salary Payable</span><span>{formatMoney(payslipData.item.net_salary_payable_npr)}</span></div>
                            <div className="py-2 flex justify-between muted"><span>Amount Disbursed</span><span>{formatMoney(payslipData.item.paid_amount_npr)}</span></div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
