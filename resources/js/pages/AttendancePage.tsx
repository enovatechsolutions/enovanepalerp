import React, { useEffect, useState } from 'react';
import { CheckCircle2, Clock, XCircle } from 'lucide-react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { AttendanceLogRow, Employee, EmploymentContract } from '../types';

interface WeeklyRollup {
    employee_id: number;
    employee_name: string;
    week_start: string;
    days_logged: number;
    regular_hours: string;
    overtime_hours: string;
    scheduled_weekly_hours: string;
    exceeds_scheduled_weekly: boolean;
}

interface MonthlyRollup {
    employee_id: number;
    employee_name: string;
    bs_period: string;
    days_present: number;
    approved_leave_days: number;
    unpaid_or_absent_days: number;
    regular_hours: string;
    overtime_hours: string;
    approved_regular_hours: string;
}

interface ContractRollup {
    employment_contract_id: number;
    contract_number: string;
    employee_id: number;
    employee_name: string;
    total_days_present: number;
    cumulative_regular_hours: string;
    cumulative_overtime_hours: string;
}

export function AttendancePage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('attendance.manage');

    const [tab, setTab] = useState<'daily' | 'weekly' | 'monthly' | 'contract'>('daily');
    const [employees, setEmployees] = useState<Employee[]>([]);
    const [contracts, setContracts] = useState<EmploymentContract[]>([]);
    const [dailyLogs, setDailyLogs] = useState<AttendanceLogRow[]>([]);
    const [weeklyTotals, setWeeklyTotals] = useState<WeeklyRollup[]>([]);
    const [monthlyTotals, setMonthlyTotals] = useState<MonthlyRollup[]>([]);
    const [contractTotals, setContractTotals] = useState<ContractRollup[]>([]);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [filterEmp, setFilterEmp] = useState('');
    const [filterPeriod, setFilterPeriod] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);

    const [form, setForm] = useState({
        employee_id: '',
        employment_contract_id: '',
        work_date: new Date().toISOString().slice(0, 10),
        hours_worked: '3.5',
        overtime_hours: '0',
        status: 'present',
        task_notes: '',
    });

    const loadAttendance = () => {
        const params = new URLSearchParams();
        if (filterEmp) params.set('employee_id', filterEmp);
        if (filterPeriod) params.set('bs_period', filterPeriod);
        const qs = params.toString() ? `?${params.toString()}` : '';

        apiRequest<{
            data: {
                daily_logs: AttendanceLogRow[];
                weekly_totals: WeeklyRollup[];
                monthly_totals: MonthlyRollup[];
                contract_totals: ContractRollup[];
            };
        }>(`/attendance${qs}`).then((r) => {
            setDailyLogs(r.data.daily_logs);
            setWeeklyTotals(r.data.weekly_totals);
            setMonthlyTotals(r.data.monthly_totals);
            setContractTotals(r.data.contract_totals);
        });
    };

    useEffect(() => {
        apiRequest<{ data: Employee[] }>('/employees').then((r) => setEmployees(r.data));
        apiRequest<{ data: EmploymentContract[] }>('/employment-contracts').then((r) => setContracts(r.data));
    }, []);

    useEffect(() => {
        loadAttendance();
    }, [filterEmp, filterPeriod]);

    const employeeContracts = contracts.filter((c) => String(c.employee_id) === form.employee_id);

    const submitLog = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/attendance', {
                method: 'POST',
                body: JSON.stringify({
                    ...form,
                    employee_id: Number(form.employee_id),
                    employment_contract_id: Number(form.employment_contract_id),
                    hours_worked: Number(form.hours_worked),
                    overtime_hours: Number(form.overtime_hours || 0),
                }),
            });
            setMessage('Attendance timesheet entry recorded (pending manager approval).');
            loadAttendance();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to log attendance');
        }
    };

    const handleApproval = async (decision: 'approved' | 'rejected') => {
        if (selectedIds.length === 0) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest('/attendance/approve', {
                method: 'POST',
                body: JSON.stringify({ attendance_log_ids: selectedIds, decision }),
            });
            setSelectedIds([]);
            setMessage(`Selected logs marked as ${decision}.`);
            loadAttendance();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Approval action failed');
        }
    };

    const toggleSelect = (id: number) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Attendance & Working Hours"
                subtitle="Daily timesheets, leave/absence tracking, manager approvals, and weekly/monthly/cumulative contract hour rollups."
            />

            {error && <div className="alert alert--bad">{error}</div>}
            {message && <div className="alert alert--good">{message}</div>}

            {canManage && (
                <form onSubmit={submitLog} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Log Daily Attendance / Timesheet</h2>
                        <p>Select employee and active contract; overtime (1.5x) and hourly contracts compute from approved logs.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-6 gap-3 items-start">
                        <div>
                            <label className="field-label">Employee *</label>
                            <select
                                required
                                value={form.employee_id}
                                onChange={(e) => {
                                    const empId = e.target.value;
                                    const firstCon = contracts.find((c) => String(c.employee_id) === empId && c.status === 'active');
                                    setForm({
                                        ...form,
                                        employee_id: empId,
                                        employment_contract_id: firstCon ? String(firstCon.id) : '',
                                    });
                                }}
                                className="select"
                            >
                                <option value="">Select employee...</option>
                                {employees.map((emp) => (
                                    <option key={emp.id} value={emp.id}>
                                        {emp.employee_code} — {emp.full_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="field-label">Employment Contract *</label>
                            <select
                                required
                                value={form.employment_contract_id}
                                onChange={(e) => setForm({ ...form, employment_contract_id: e.target.value })}
                                className="select"
                            >
                                <option value="">Select contract...</option>
                                {employeeContracts.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.contract_number} ({Number(c.working_hours_per_week)}h/wk)
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="field-label">Work Date *</label>
                            <DualDateInput value={form.work_date} onChange={(v) => setForm({ ...form, work_date: v })} />
                        </div>
                        <div>
                            <label className="field-label">Regular Hours</label>
                            <input
                                type="number"
                                step="0.25"
                                placeholder="e.g. 8.00"
                                value={form.hours_worked}
                                onChange={(e) => setForm({ ...form, hours_worked: e.target.value })}
                                className="input font-mono"
                            />
                        </div>
                        <div>
                            <label className="field-label">Overtime Hours</label>
                            <input
                                type="number"
                                step="0.25"
                                placeholder="e.g. 0.00"
                                value={form.overtime_hours}
                                onChange={(e) => setForm({ ...form, overtime_hours: e.target.value })}
                                className="input font-mono"
                            />
                        </div>
                        <div>
                            <label className="field-label">Attendance Status</label>
                            <select
                                value={form.status}
                                onChange={(e) => setForm({ ...form, status: e.target.value })}
                                className="select"
                            >
                                <option value="present">Present</option>
                                <option value="leave_annual">Approved Annual Leave</option>
                                <option value="leave_sick">Approved Sick Leave</option>
                                <option value="leave_unpaid">Unpaid Leave</option>
                                <option value="absent">Absent</option>
                                <option value="holiday">Public Holiday</option>
                            </select>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="flex-1 min-w-[240px]">
                            <label className="field-label">Task Notes / Deliverables</label>
                            <input
                                placeholder="Task notes / deliverables under manager supervision"
                                value={form.task_notes}
                                onChange={(e) => setForm({ ...form, task_notes: e.target.value })}
                                className="input"
                            />
                        </div>
                        <button type="submit" className="btn btn--primary">
                            <Clock className="w-4 h-4" /> Save Entry
                        </button>
                    </div>
                </form>
            )}

            <div className="card flex flex-wrap items-end justify-between gap-3 py-3">
                <div className="flex flex-wrap items-end gap-3">
                    <div>
                        <label className="field-label--sub">Filter by Employee</label>
                        <select value={filterEmp} onChange={(e) => setFilterEmp(e.target.value)} className="select w-auto min-w-[180px]">
                            <option value="">All Employees</option>
                            {employees.map((e) => (
                                <option key={e.id} value={e.id}>
                                    {e.full_name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="field-label--sub">Filter by BS Period</label>
                        <input
                            placeholder="e.g. 2083-04"
                            value={filterPeriod}
                            onChange={(e) => setFilterPeriod(e.target.value)}
                            className="input w-48 font-mono"
                        />
                    </div>
                </div>
                {canManage && selectedIds.length > 0 && (
                    <div className="flex gap-2">
                        <button type="button" onClick={() => handleApproval('approved')} className="btn btn--sm btn--primary">
                            <CheckCircle2 className="w-3.5 h-3.5" /> Approve ({selectedIds.length})
                        </button>
                        <button type="button" onClick={() => handleApproval('rejected')} className="btn btn--sm">
                            <XCircle className="w-3.5 h-3.5" /> Reject
                        </button>
                    </div>
                )}
            </div>

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Attendance views"
                items={[
                    { key: 'daily', label: 'Daily Timesheets', count: dailyLogs.length },
                    { key: 'weekly', label: 'Weekly Rollups', count: weeklyTotals.length },
                    { key: 'monthly', label: 'Monthly BS Totals', count: monthlyTotals.length },
                    { key: 'contract', label: 'Contract Cumulative', count: contractTotals.length },
                ]}
            />

            {tab === 'daily' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    {canManage && <th className="w-10">Pick</th>}
                                    <th>Date (BS / AD)</th>
                                    <th>Employee</th>
                                    <th className="hide-sm">Status & Notes</th>
                                    <th className="r">Hours / OT</th>
                                    <th>Manager Approval</th>
                                </tr>
                            </thead>
                            <tbody>
                                {dailyLogs.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="text-center py-8 muted">
                                            No attendance logs found for the current filter.
                                        </td>
                                    </tr>
                                ) : (
                                    dailyLogs.map((l) => (
                                        <tr key={l.id}>
                                            {canManage && (
                                                <td>
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedIds.includes(l.id)}
                                                        onChange={() => toggleSelect(l.id)}
                                                    />
                                                </td>
                                            )}
                                            <td className="font-mono text-[12.5px]">
                                                <div>{l.bs_date} ({l.bs_period})</div>
                                                <div className="muted">{l.work_date}</div>
                                            </td>
                                            <td>
                                                <div className="bold">{l.employee?.full_name}</div>
                                                <div className="muted font-mono text-[12px]">{l.contract?.contract_number}</div>
                                            </td>
                                            <td className="hide-sm text-[12.5px]">
                                                <span className="pill pill--neutral">{l.status.replaceAll('_', ' ')}</span>
                                                {l.task_notes && <div className="muted mt-0.5">{l.task_notes}</div>}
                                            </td>
                                            <td className="r font-mono bold">
                                                {l.hours_worked}h {Number(l.overtime_hours) > 0 ? `+ ${l.overtime_hours}h OT` : ''}
                                            </td>
                                            <td>
                                                <span
                                                    className={`pill ${
                                                        l.approval_status === 'approved'
                                                            ? 'pill--good'
                                                            : l.approval_status === 'rejected'
                                                            ? 'pill--bad'
                                                            : 'pill--warn'
                                                    }`}
                                                >
                                                    {l.approval_status}
                                                </span>
                                                {l.approver && <div className="text-[11px] muted mt-0.5">by {l.approver.name}</div>}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'weekly' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Week Starting</th>
                                    <th>Employee</th>
                                    <th className="r">Days Logged</th>
                                    <th className="r">Actual Hours</th>
                                    <th className="r">Scheduled Cap</th>
                                    <th>Check</th>
                                </tr>
                            </thead>
                            <tbody>
                                {weeklyTotals.map((w, idx) => (
                                    <tr key={idx}>
                                        <td className="font-mono">{w.week_start}</td>
                                        <td className="bold">{w.employee_name}</td>
                                        <td className="r font-mono">{w.days_logged}</td>
                                        <td className="r font-mono bold">{w.regular_hours}h</td>
                                        <td className="r font-mono muted">{w.scheduled_weekly_hours}h/wk</td>
                                        <td>
                                            <span className={`pill ${w.exceeds_scheduled_weekly ? 'pill--warn' : 'pill--good'}`}>
                                                {w.exceeds_scheduled_weekly ? 'Over Weekly Limit' : 'Within Schedule'}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'monthly' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>BS Period</th>
                                    <th>Employee</th>
                                    <th className="r">Present</th>
                                    <th className="r">Leave / Absent</th>
                                    <th className="r">Total Hours</th>
                                    <th className="r">Approved Hours</th>
                                </tr>
                            </thead>
                            <tbody>
                                {monthlyTotals.map((m, idx) => (
                                    <tr key={idx}>
                                        <td className="font-mono bold">{m.bs_period}</td>
                                        <td>{m.employee_name}</td>
                                        <td className="r font-mono">{m.days_present}</td>
                                        <td className="r font-mono muted">{m.approved_leave_days} / {m.unpaid_or_absent_days}</td>
                                        <td className="r font-mono">{m.regular_hours}h (+{m.overtime_hours}h OT)</td>
                                        <td className="r font-mono bold">{m.approved_regular_hours}h</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'contract' && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Contract #</th>
                                    <th>Employee</th>
                                    <th className="r">Total Days Present</th>
                                    <th className="r">Cumulative Regular Hours</th>
                                    <th className="r">Cumulative OT Hours</th>
                                </tr>
                            </thead>
                            <tbody>
                                {contractTotals.map((c) => (
                                    <tr key={c.employment_contract_id}>
                                        <td className="font-mono bold">{c.contract_number}</td>
                                        <td>{c.employee_name}</td>
                                        <td className="r font-mono">{c.total_days_present}</td>
                                        <td className="r font-mono bold">{c.cumulative_regular_hours}h</td>
                                        <td className="r font-mono">{c.cumulative_overtime_hours}h</td>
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
