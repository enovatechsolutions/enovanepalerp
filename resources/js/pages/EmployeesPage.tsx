import React, { useEffect, useState } from 'react';
import { FileText, Plus, Printer, Upload, Download, ShieldCheck } from 'lucide-react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney, getAuthToken } from '../lib/api';
import {
    Account,
    Employee,
    EmploymentContract,
    FiscalYear,
    PayrollStatutoryConfig,
    PayrollTaxSlab,
} from '../types';

export function EmployeesPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('employees.manage');

    const [tab, setTab] = useState<'employees' | 'contracts' | 'rules'>('employees');
    const [employees, setEmployees] = useState<Employee[]>([]);
    const [contracts, setContracts] = useState<EmploymentContract[]>([]);
    const [slabs, setSlabs] = useState<PayrollTaxSlab[]>([]);
    const [configs, setConfigs] = useState<PayrollStatutoryConfig[]>([]);
    const [fiscalYears, setFiscalYears] = useState<FiscalYear[]>([]);
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);

    // Employee create/edit state
    const [editingEmpId, setEditingEmpId] = useState<number | null>(null);
    const [empForm, setEmpForm] = useState({
        full_name: '',
        gender: 'male',
        marital_status: 'single',
        email: '',
        phone: '',
        permanent_address: '',
        temporary_address: '',
        national_id_number: '',
        pan_number: '',
        is_pan_registered: false,
        is_vat_registered: false,
        ssf_number: '',
        ssf_registration_status: 'not_registered',
        ssf_enrolled_other_employer: false,
        bank_name: '',
        bank_account_number: '',
        bank_branch: '',
        emergency_contact_name: '',
        emergency_contact_relation: '',
        emergency_contact_phone: '',
        employment_status: 'active',
        notes: '',
    });

    // Tax declaration modal state
    const [declEmployee, setDeclEmployee] = useState<Employee | null>(null);
    const [declForm, setDeclForm] = useState({
        fiscal_year_id: '',
        other_employer_annual_income_npr: '0',
        other_employer_tax_deducted_npr: '0',
        approved_retirement_deduction_npr: '0',
        life_insurance_deduction_npr: '0',
        claim_female_rebate: false,
        declaration_date: new Date().toISOString().slice(0, 10),
        notes: '',
    });

    // Contract create / edit state
    const [editingContractId, setEditingContractId] = useState<number | null>(null);
    const [conForm, setConForm] = useState({
        employee_id: '',
        employment_type: 'part_time',
        employment_basis: 'time_based',
        job_title: '',
        department: 'Engineering',
        responsibilities: '',
        start_date: new Date().toISOString().slice(0, 10),
        end_date: '',
        working_hours_per_week: '10',
        working_days_per_week: '3',
        payment_frequency: 'monthly',
        monthly_gross_salary: '20000',
        basic_salary: '20000',
        allowance_amount: '0',
        hourly_rate: '0',
        total_contract_value: '60000',
        apply_ssf: false,
        apply_pf_gratuity: false,
        festival_allowance_eligible: true,
        employer_bears_tax: false,
        salary_expense_account_id: '',
        terms_summary: '',
        status: 'active',
    });

    // Printable contract modal
    const [contractDoc, setContractDoc] = useState<{
        company: { legal_name: string; pan_number: string | null; address_line_1: string | null; city: string } | null;
        contract: EmploymentContract;
        employee: Employee;
        legal_notices: string[];
    } | null>(null);

    const loadAll = () => {
        apiRequest<{ data: Employee[] }>('/employees').then((r) => setEmployees(r.data));
        apiRequest<{ data: EmploymentContract[] }>('/employment-contracts').then((r) => setContracts(r.data));
        apiRequest<{ data: PayrollTaxSlab[] }>('/payroll-tax-slabs').then((r) => setSlabs(r.data));
        apiRequest<{ data: PayrollStatutoryConfig[] }>('/payroll-statutory-configs').then((r) => setConfigs(r.data));
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years').then((r) => {
            setFiscalYears(r.data);
            const active = r.data.find((f) => f.is_active);
            if (active && !declForm.fiscal_year_id) {
                setDeclForm((prev) => ({ ...prev, fiscal_year_id: String(active.id) }));
            }
        });
        apiRequest<{ data: Account[] }>('/accounts').then((r) => {
            const exp = r.data.filter((a) => a.type === 'expense');
            setAccounts(exp);
            const sal = exp.find((a) => a.code === '5100') ?? exp[0];
            if (sal && !conForm.salary_expense_account_id) {
                setConForm((prev) => ({ ...prev, salary_expense_account_id: String(sal.id) }));
            }
        });
    };

    useEffect(() => {
        loadAll();
    }, []);

    const resetEmpForm = () => {
        setEditingEmpId(null);
        setEmpForm({
            full_name: '',
            gender: 'male',
            marital_status: 'single',
            email: '',
            phone: '',
            permanent_address: '',
            temporary_address: '',
            national_id_number: '',
            pan_number: '',
            is_pan_registered: false,
            is_vat_registered: false,
            ssf_number: '',
            ssf_registration_status: 'not_registered',
            ssf_enrolled_other_employer: false,
            bank_name: '',
            bank_account_number: '',
            bank_branch: '',
            emergency_contact_name: '',
            emergency_contact_relation: '',
            emergency_contact_phone: '',
            employment_status: 'active',
            notes: '',
        });
    };

    const submitEmployee = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            const payload = {
                ...empForm,
                pan_number: empForm.pan_number.trim() || null,
            };
            if (editingEmpId) {
                await apiRequest(`/employees/${editingEmpId}`, { method: 'PUT', body: JSON.stringify(payload) });
                setMessage('Employee record updated.');
            } else {
                await apiRequest('/employees', { method: 'POST', body: JSON.stringify(payload) });
                setMessage('Employee created successfully.');
            }
            resetEmpForm();
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save employee');
        }
    };

    const startEditEmployee = (emp: Employee) => {
        setEditingEmpId(emp.id);
        setEmpForm({
            full_name: emp.full_name,
            gender: emp.gender,
            marital_status: emp.marital_status,
            email: emp.email ?? '',
            phone: emp.phone ?? '',
            permanent_address: emp.permanent_address ?? '',
            temporary_address: emp.temporary_address ?? '',
            national_id_number: emp.national_id_number ?? '',
            pan_number: emp.pan_number ?? '',
            is_pan_registered: emp.is_pan_registered,
            is_vat_registered: emp.is_vat_registered,
            ssf_number: emp.ssf_number ?? '',
            ssf_registration_status: emp.ssf_registration_status,
            ssf_enrolled_other_employer: emp.ssf_enrolled_other_employer,
            bank_name: emp.bank_name ?? '',
            bank_account_number: emp.bank_account_number ?? '',
            bank_branch: emp.bank_branch ?? '',
            emergency_contact_name: emp.emergency_contact_name ?? '',
            emergency_contact_relation: emp.emergency_contact_relation ?? '',
            emergency_contact_phone: emp.emergency_contact_phone ?? '',
            employment_status: emp.employment_status,
            notes: emp.notes ?? '',
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const submitDeclaration = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!declEmployee) return;
        setError(null);
        try {
            await apiRequest(`/employees/${declEmployee.id}/tax-declarations`, {
                method: 'POST',
                body: JSON.stringify({
                    ...declForm,
                    fiscal_year_id: Number(declForm.fiscal_year_id),
                    other_employer_annual_income_npr: Number(declForm.other_employer_annual_income_npr),
                    other_employer_tax_deducted_npr: Number(declForm.other_employer_tax_deducted_npr),
                    approved_retirement_deduction_npr: Number(declForm.approved_retirement_deduction_npr),
                    life_insurance_deduction_npr: Number(declForm.life_insurance_deduction_npr),
                }),
            });
            setMessage(`Tax declaration saved for ${declEmployee.full_name}.`);
            setDeclEmployee(null);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save tax declaration');
        }
    };

    const resetConForm = () => {
        setEditingContractId(null);
        const sal = accounts.find((a) => a.code === '5100') ?? accounts[0];
        setConForm({
            employee_id: '',
            employment_type: 'part_time',
            employment_basis: 'time_based',
            job_title: '',
            department: 'Engineering',
            responsibilities: '',
            start_date: new Date().toISOString().slice(0, 10),
            end_date: '',
            working_hours_per_week: '10',
            working_days_per_week: '3',
            payment_frequency: 'monthly',
            monthly_gross_salary: '20000',
            basic_salary: '20000',
            allowance_amount: '0',
            hourly_rate: '0',
            total_contract_value: '60000',
            apply_ssf: false,
            apply_pf_gratuity: false,
            festival_allowance_eligible: true,
            employer_bears_tax: false,
            salary_expense_account_id: sal ? String(sal.id) : '',
            terms_summary: '',
            status: 'active',
        });
    };

    const startEditContract = (c: EmploymentContract) => {
        setEditingContractId(c.id);
        setConForm({
            employee_id: String(c.employee_id),
            employment_type: c.employment_type,
            employment_basis: c.employment_basis,
            job_title: c.job_title,
            department: c.department ?? '',
            responsibilities: c.responsibilities ?? '',
            start_date: c.start_date,
            end_date: c.end_date ?? '',
            working_hours_per_week: String(Number(c.working_hours_per_week)),
            working_days_per_week: String(c.working_days_per_week),
            payment_frequency: c.payment_frequency,
            monthly_gross_salary: String(Number(c.monthly_gross_salary)),
            basic_salary: String(Number(c.basic_salary)),
            allowance_amount: String(Number(c.allowance_amount)),
            hourly_rate: String(Number(c.hourly_rate)),
            total_contract_value: c.total_contract_value ? String(Number(c.total_contract_value)) : '',
            apply_ssf: c.apply_ssf,
            apply_pf_gratuity: c.apply_pf_gratuity,
            festival_allowance_eligible: c.festival_allowance_eligible,
            employer_bears_tax: Boolean(c.employer_bears_tax),
            salary_expense_account_id: String(c.salary_expense_account_id),
            terms_summary: c.terms_summary ?? '',
            status: c.status,
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const deleteContract = async (c: EmploymentContract) => {
        if (!window.confirm(`Delete contract ${c.contract_number}?`)) return;
        setError(null);
        setMessage(null);
        try {
            await apiRequest(`/employment-contracts/${c.id}`, { method: 'DELETE' });
            if (editingContractId === c.id) {
                resetConForm();
            }
            setMessage(`Deleted contract ${c.contract_number}.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to delete contract');
        }
    };

    const submitContract = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setMessage(null);
        try {
            const payload = {
                ...conForm,
                employee_id: Number(conForm.employee_id),
                end_date: conForm.end_date || null,
                working_hours_per_week: Number(conForm.working_hours_per_week),
                working_days_per_week: Number(conForm.working_days_per_week),
                monthly_gross_salary: Number(conForm.monthly_gross_salary),
                basic_salary: Number(conForm.basic_salary),
                allowance_amount: Number(conForm.allowance_amount || 0),
                hourly_rate: Number(conForm.hourly_rate || 0),
                total_contract_value: conForm.total_contract_value ? Number(conForm.total_contract_value) : null,
                salary_expense_account_id: conForm.salary_expense_account_id ? Number(conForm.salary_expense_account_id) : null,
            };

            if (editingContractId) {
                await apiRequest(`/employment-contracts/${editingContractId}`, {
                    method: 'PUT',
                    body: JSON.stringify(payload),
                });
                setMessage('Employment contract updated.');
            } else {
                await apiRequest('/employment-contracts', {
                    method: 'POST',
                    body: JSON.stringify(payload),
                });
                setMessage('Employment contract created.');
            }
            resetConForm();
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save contract');
        }
    };

    const uploadAttachment = async (type: 'employee' | 'employment_contract', id: number, file: File | undefined) => {
        if (!file) return;
        setError(null);
        const fd = new FormData();
        fd.append('type', type);
        fd.append('id', String(id));
        fd.append('file', file);
        try {
            await apiRequest('/attachments', { method: 'POST', body: fd });
            setMessage(`Uploaded ${file.name}.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Upload failed');
        }
    };

    const downloadAttachment = async (attachmentId: number, fileName: string) => {
        const token = getAuthToken();
        const res = await fetch(`/api/v1/attachments/${attachmentId}/download`, {
            headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) return;
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = fileName;
        a.click();
        URL.revokeObjectURL(url);
    };

    const openContractDoc = async (contractId: number) => {
        try {
            const res = await apiRequest<{ data: typeof contractDoc }>(`/employment-contracts/${contractId}/document`);
            setContractDoc(res.data);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to load contract document');
        }
    };

    const updateSlabRate = async (slab: PayrollTaxSlab) => {
        const next = window.prompt(`Update rate % for "${slab.slab_name}":`, slab.rate_percent);
        if (next === null) return;
        try {
            await apiRequest(`/payroll-tax-slabs/${slab.id}`, {
                method: 'PUT',
                body: JSON.stringify({ rate_percent: Number(next) }),
            });
            setMessage(`Updated slab rate to ${next}%.`);
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update slab');
        }
    };

    const updateStatutoryRates = async (cfg: PayrollStatutoryConfig) => {
        const ssfEmp = window.prompt('Employee SSF %:', cfg.ssf_employee_rate);
        if (ssfEmp === null) return;
        const ssfEr = window.prompt('Employer SSF %:', cfg.ssf_employer_rate);
        if (ssfEr === null) return;
        try {
            await apiRequest(`/payroll-statutory-configs/${cfg.id}`, {
                method: 'PUT',
                body: JSON.stringify({
                    ssf_employee_rate: Number(ssfEmp),
                    ssf_employer_rate: Number(ssfEr),
                }),
            });
            setMessage('Updated statutory configuration.');
            loadAll();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to update config');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Employees, Contracts & Nepal Tax Rules"
                subtitle="Manage full-time, part-time, time-based, and contract staff, PAN/SSF compliance separate from freelance vendors, and FY-based tax slabs."
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Employees & Contracts"
                items={[
                    { key: 'employees', label: 'Employee Directory', count: employees.length },
                    { key: 'contracts', label: 'Employment Contracts', count: contracts.length },
                    { key: 'rules', label: 'FY Tax Slabs & SSF Rules', count: slabs.length },
                ]}
            />

            {error && <div className="alert alert--bad">{error}</div>}
            {message && <div className="alert alert--good">{message}</div>}

            {tab === 'employees' && (
                <>
                    <div className="alert alert--info text-[12.5px]">
                        <ShieldCheck className="inline w-4 h-4 mr-1.5 -mt-0.5" />
                        Employee PAN registration does <strong>not</strong> classify an employee under supervision as a freelance contractor. Employment salary TDS/SST and vendor service TDS are kept strictly separated.
                    </div>

                    {canManage && (
                        <form onSubmit={submitEmployee} className="card space-y-4">
                            <div className="flex items-center justify-between gap-3">
                                <div className="chead mb-0">
                                    <h2>{editingEmpId ? 'Edit Employee Profile' : 'Add Employee Profile'}</h2>
                                    <p>Identity, PAN/VAT flags, SSF compliance status, bank account, and emergency contact.</p>
                                </div>
                                {editingEmpId && (
                                    <button type="button" onClick={resetEmpForm} className="btn btn--sm">
                                        Cancel Edit
                                    </button>
                                )}
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-4 gap-3 items-start">
                                <div>
                                    <label className="field-label">Full Name *</label>
                                    <input
                                        required
                                        placeholder="e.g. Sita Sharma"
                                        value={empForm.full_name}
                                        onChange={(e) => setEmpForm({ ...empForm, full_name: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Gender *</label>
                                    <select
                                        value={empForm.gender}
                                        onChange={(e) => setEmpForm({ ...empForm, gender: e.target.value })}
                                        className="select"
                                    >
                                        <option value="male">Male</option>
                                        <option value="female">Female (10% Tax Rebate Eligible)</option>
                                        <option value="other">Other</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Marital Status *</label>
                                    <select
                                        value={empForm.marital_status}
                                        onChange={(e) => setEmpForm({ ...empForm, marital_status: e.target.value })}
                                        className="select"
                                    >
                                        <option value="single">Single</option>
                                        <option value="married">Married</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Employment Status</label>
                                    <select
                                        value={empForm.employment_status}
                                        onChange={(e) => setEmpForm({ ...empForm, employment_status: e.target.value })}
                                        className="select"
                                    >
                                        <option value="active">Active</option>
                                        <option value="on_leave">On Leave</option>
                                        <option value="completed">Completed</option>
                                        <option value="terminated">Terminated</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Email Address</label>
                                    <input
                                        type="email"
                                        placeholder="employee@company.com"
                                        value={empForm.email}
                                        onChange={(e) => setEmpForm({ ...empForm, email: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Phone Number</label>
                                    <input
                                        placeholder="e.g. 98XXXXXXXX"
                                        value={empForm.phone}
                                        onChange={(e) => setEmpForm({ ...empForm, phone: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Permanent Address</label>
                                    <input
                                        placeholder="District / Municipality / Ward"
                                        value={empForm.permanent_address}
                                        onChange={(e) => setEmpForm({ ...empForm, permanent_address: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Temporary Address</label>
                                    <input
                                        placeholder="Current residential address"
                                        value={empForm.temporary_address}
                                        onChange={(e) => setEmpForm({ ...empForm, temporary_address: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Citizenship / National ID No.</label>
                                    <input
                                        placeholder="e.g. 27-01-75-12345"
                                        value={empForm.national_id_number}
                                        onChange={(e) => setEmpForm({ ...empForm, national_id_number: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">PAN Number</label>
                                    <input
                                        placeholder="9-digit PAN (e.g. 123456789)"
                                        value={empForm.pan_number}
                                        onChange={(e) =>
                                            setEmpForm({
                                                ...empForm,
                                                pan_number: e.target.value,
                                                is_pan_registered: e.target.value.trim().length > 0,
                                            })
                                        }
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">SSF Registration Status</label>
                                    <select
                                        value={empForm.ssf_registration_status}
                                        onChange={(e) => setEmpForm({ ...empForm, ssf_registration_status: e.target.value })}
                                        className="select"
                                    >
                                        <option value="not_registered">Not Currently Registered</option>
                                        <option value="enrolled_enova">Enrolled via Enova</option>
                                        <option value="enrolled_other_employer">Enrolled via Other Employer</option>
                                        <option value="exempt_pending_review">Exempt / Pending Legal Review</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">SSF Number</label>
                                    <input
                                        placeholder="SSF number (if enrolled)"
                                        value={empForm.ssf_number}
                                        onChange={(e) => setEmpForm({ ...empForm, ssf_number: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Bank Name</label>
                                    <input
                                        placeholder="e.g. Global IME Bank"
                                        value={empForm.bank_name}
                                        onChange={(e) => setEmpForm({ ...empForm, bank_name: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Bank Account Number</label>
                                    <input
                                        placeholder="e.g. 00101010012345"
                                        value={empForm.bank_account_number}
                                        onChange={(e) => setEmpForm({ ...empForm, bank_account_number: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Emergency Contact Name</label>
                                    <input
                                        placeholder="Full name of emergency contact"
                                        value={empForm.emergency_contact_name}
                                        onChange={(e) => setEmpForm({ ...empForm, emergency_contact_name: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Emergency Contact Relation</label>
                                    <input
                                        placeholder="e.g. Father, Spouse"
                                        value={empForm.emergency_contact_relation}
                                        onChange={(e) => setEmpForm({ ...empForm, emergency_contact_relation: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Emergency Contact Phone</label>
                                    <input
                                        placeholder="e.g. 98XXXXXXXX"
                                        value={empForm.emergency_contact_phone}
                                        onChange={(e) => setEmpForm({ ...empForm, emergency_contact_phone: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-5 text-[13px]">
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={empForm.is_pan_registered}
                                        onChange={(e) => setEmpForm({ ...empForm, is_pan_registered: e.target.checked })}
                                    />
                                    <span>PAN Registered (Salary Tax Tracking)</span>
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={empForm.is_vat_registered}
                                        onChange={(e) => setEmpForm({ ...empForm, is_vat_registered: e.target.checked })}
                                    />
                                    <span>VAT Registered</span>
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={empForm.ssf_enrolled_other_employer}
                                        onChange={(e) => setEmpForm({ ...empForm, ssf_enrolled_other_employer: e.target.checked })}
                                    />
                                    <span>Already enrolled in SSF through another employer</span>
                                </label>
                            </div>

                            <div>
                                <button type="submit" className="btn btn--primary">
                                    <Plus className="w-4 h-4" />
                                    {editingEmpId ? 'Save Employee Changes' : 'Create Employee'}
                                </button>
                            </div>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Code & Name</th>
                                        <th>Tax & SSF Compliance</th>
                                        <th className="hide-sm">Bank Account</th>
                                        <th className="hide-sm">Other Employer Income</th>
                                        <th>Status & Docs</th>
                                        <th className="r">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {employees.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="text-center py-8 muted">
                                                No employees recorded yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        employees.map((emp) => (
                                            <tr key={emp.id}>
                                                <td className="m-main">
                                                    <div className="bold">{emp.full_name}</div>
                                                    <div className="muted font-mono text-[12px]">
                                                        {emp.employee_code} · {emp.phone || emp.email || 'No contact'}
                                                    </div>
                                                </td>
                                                <td className="m-sub text-[12.5px]">
                                                    <div>
                                                        PAN: <span className="font-mono">{emp.pan_number || 'None'}</span>{' '}
                                                        <span className={`pill ${emp.is_pan_registered ? 'pill--good' : 'pill--neutral'}`}>
                                                            {emp.is_pan_registered ? 'PAN Reg' : 'No PAN'}
                                                        </span>
                                                        {emp.is_vat_registered ? ' · VAT' : ' · Non-VAT'}
                                                    </div>
                                                    <div className="muted mt-0.5">SSF: {emp.ssf_registration_status.replaceAll('_', ' ')}</div>
                                                </td>
                                                <td className="hide-sm text-[12.5px]">
                                                    <div>{emp.bank_name || '—'}</div>
                                                    <div className="muted font-mono">{emp.bank_account_number || '—'}</div>
                                                </td>
                                                <td className="hide-sm text-[12.5px]">
                                                    {emp.tax_declarations && emp.tax_declarations.length > 0 ? (
                                                        emp.tax_declarations.map((d) => (
                                                            <div key={d.id} className="font-mono">
                                                                FY {d.fiscal_year?.code}: {formatMoney(d.other_employer_annual_income_npr)}
                                                            </div>
                                                        ))
                                                    ) : (
                                                        <span className="muted">None declared</span>
                                                    )}
                                                </td>
                                                <td className="m-tag">
                                                    <span
                                                        className={`pill ${
                                                            emp.employment_status === 'active'
                                                                ? 'pill--good'
                                                                : emp.employment_status === 'completed'
                                                                ? 'pill--neutral'
                                                                : 'pill--warn'
                                                        }`}
                                                    >
                                                        {emp.employment_status}
                                                    </span>
                                                    {emp.attachments && emp.attachments.length > 0 && (
                                                        <div className="mt-1 space-y-0.5">
                                                            {emp.attachments.map((att) => (
                                                                <button
                                                                    key={att.id}
                                                                    type="button"
                                                                    onClick={() => downloadAttachment(att.id, att.file_name)}
                                                                    className="text-[11.5px] underline flex items-center gap-1 text-left"
                                                                >
                                                                    <Download className="w-3 h-3" /> {att.file_name}
                                                                </button>
                                                            ))}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="r m-act">
                                                    <div className="flex justify-end flex-wrap gap-1.5">
                                                        {canManage && (
                                                            <>
                                                                <button type="button" onClick={() => startEditEmployee(emp)} className="btn btn--sm">
                                                                    Edit
                                                                </button>
                                                                <button type="button" onClick={() => setDeclEmployee(emp)} className="btn btn--sm">
                                                                    Tax Decl.
                                                                </button>
                                                                <label className="btn btn--sm cursor-pointer">
                                                                    <Upload className="w-3.5 h-3.5" /> ID Doc
                                                                    <input
                                                                        type="file"
                                                                        className="hidden"
                                                                        onChange={(e) => uploadAttachment('employee', emp.id, e.target.files?.[0])}
                                                                    />
                                                                </label>
                                                            </>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'contracts' && (
                <>
                    {canManage && (
                        <form onSubmit={submitContract} className="card space-y-4">
                            <div className="flex items-center justify-between gap-3">
                                <div className="chead mb-0">
                                    <h2>{editingContractId ? 'Edit Employment Contract' : 'Create Employment Contract'}</h2>
                                    <p>Supports full-time, part-time (e.g. 3 months, 10 hrs/wk, 3 days/wk), time-based, hourly, or project contracts.</p>
                                </div>
                                {editingContractId && (
                                    <button type="button" onClick={resetConForm} className="btn btn--sm">
                                        Cancel Edit
                                    </button>
                                )}
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-4 gap-3 items-start">
                                <div>
                                    <label className="field-label">Employee *</label>
                                    <select
                                        required
                                        disabled={Boolean(editingContractId)}
                                        value={conForm.employee_id}
                                        onChange={(e) => setConForm({ ...conForm, employee_id: e.target.value })}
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
                                    <label className="field-label">Employment Type *</label>
                                    <select
                                        value={conForm.employment_type}
                                        onChange={(e) => setConForm({ ...conForm, employment_type: e.target.value })}
                                        className="select"
                                    >
                                        <option value="part_time">Part-time Employee</option>
                                        <option value="full_time">Full-time Employee</option>
                                        <option value="time_based">Time-based Employment</option>
                                        <option value="contract_based">Fixed Contract-based</option>
                                        <option value="work_based">Work-based Employment</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Pay Basis *</label>
                                    <select
                                        value={conForm.employment_basis}
                                        onChange={(e) => setConForm({ ...conForm, employment_basis: e.target.value })}
                                        className="select"
                                    >
                                        <option value="time_based">Time-based (Fixed Monthly)</option>
                                        <option value="monthly_salary">Monthly Salary</option>
                                        <option value="hourly">Hourly Timesheet * Rate</option>
                                        <option value="work_based">Work-based</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="field-label">Job Title *</label>
                                    <input
                                        required
                                        placeholder="e.g. Junior Web Developer"
                                        value={conForm.job_title}
                                        onChange={(e) => setConForm({ ...conForm, job_title: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Start Date (BS/AD) *</label>
                                    <DualDateInput value={conForm.start_date} onChange={(v) => setConForm({ ...conForm, start_date: v })} />
                                </div>
                                <div>
                                    <label className="field-label">End Date (blank if open-ended)</label>
                                    <DualDateInput value={conForm.end_date} onChange={(v) => setConForm({ ...conForm, end_date: v })} />
                                </div>
                                <div>
                                    <label className="field-label">Hours / Week</label>
                                    <input
                                        type="number"
                                        step="0.5"
                                        placeholder="e.g. 10"
                                        value={conForm.working_hours_per_week}
                                        onChange={(e) => setConForm({ ...conForm, working_hours_per_week: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Days / Week</label>
                                    <input
                                        type="number"
                                        placeholder="e.g. 3"
                                        value={conForm.working_days_per_week}
                                        onChange={(e) => setConForm({ ...conForm, working_days_per_week: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Monthly Gross Salary (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="e.g. 20000"
                                        value={conForm.monthly_gross_salary}
                                        onChange={(e) =>
                                            setConForm({
                                                ...conForm,
                                                monthly_gross_salary: e.target.value,
                                                basic_salary: e.target.value,
                                            })
                                        }
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Basic Salary (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="For SSF / Festival calculation"
                                        value={conForm.basic_salary}
                                        onChange={(e) => setConForm({ ...conForm, basic_salary: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Allowance Amount (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="e.g. 0.00"
                                        value={conForm.allowance_amount}
                                        onChange={(e) => setConForm({ ...conForm, allowance_amount: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Total Contract Value (NPR)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder="e.g. 60000"
                                        value={conForm.total_contract_value}
                                        onChange={(e) => setConForm({ ...conForm, total_contract_value: e.target.value })}
                                        className="input font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="field-label">Salary Expense Account</label>
                                    <select
                                        value={conForm.salary_expense_account_id}
                                        onChange={(e) => setConForm({ ...conForm, salary_expense_account_id: e.target.value })}
                                        className="select"
                                    >
                                        <option value="">Select expense account...</option>
                                        {accounts.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.code} — {a.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className={editingContractId ? 'md:col-span-2' : 'md:col-span-3'}>
                                    <label className="field-label">Responsibilities & Supervision Notes</label>
                                    <input
                                        placeholder="Deliverables, reporting line, and scope of work"
                                        value={conForm.responsibilities}
                                        onChange={(e) => setConForm({ ...conForm, responsibilities: e.target.value })}
                                        className="input"
                                    />
                                </div>
                                {editingContractId && (
                                    <div>
                                        <label className="field-label">Contract Status</label>
                                        <select
                                            value={conForm.status}
                                            onChange={(e) => setConForm({ ...conForm, status: e.target.value })}
                                            className="select"
                                        >
                                            <option value="draft">Draft</option>
                                            <option value="active">Active</option>
                                            <option value="completed">Completed</option>
                                            <option value="terminated">Terminated</option>
                                        </select>
                                    </div>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center gap-5 text-[13px]">
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={conForm.apply_ssf}
                                        onChange={(e) => setConForm({ ...conForm, apply_ssf: e.target.checked })}
                                    />
                                    <span>Enroll SSF (11% Emp / 20% Empr + 1% SST waiver)</span>
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={conForm.apply_pf_gratuity}
                                        onChange={(e) => setConForm({ ...conForm, apply_pf_gratuity: e.target.checked })}
                                    />
                                    <span>Apply PF/Gratuity (10%+10% / 8.33%)</span>
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={conForm.festival_allowance_eligible}
                                        onChange={(e) => setConForm({ ...conForm, festival_allowance_eligible: e.target.checked })}
                                    />
                                    <span>Pro-rata Festival Allowance Eligible (Sec 37)</span>
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={conForm.employer_bears_tax}
                                        onChange={(e) => setConForm({ ...conForm, employer_bears_tax: e.target.checked })}
                                    />
                                    <span>Employer Bears Tax (Net-to-Gross: Gross = Target Net ÷ (1 - rate))</span>
                                </label>
                            </div>

                            <button type="submit" className="btn btn--primary">
                                <Plus className="w-4 h-4" />
                                {editingContractId ? 'Save Contract Changes' : 'Create Employment Contract'}
                            </button>
                        </form>
                    )}

                    <section className="card card--flush">
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>Contract # & Employee</th>
                                        <th>Type & Schedule</th>
                                        <th className="hide-sm">Duration (BS)</th>
                                        <th className="r">Monthly Gross</th>
                                        <th>Status & Signed PDF</th>
                                        <th className="r">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {contracts.map((c) => (
                                        <tr key={c.id}>
                                            <td className="m-main">
                                                <div className="bold font-mono">{c.contract_number}</div>
                                                <div className="muted text-[12.5px]">
                                                    {c.employee?.full_name} · {c.job_title}
                                                </div>
                                            </td>
                                            <td className="m-sub text-[12.5px]">
                                                <div>{c.employment_type.replaceAll('_', ' ')} ({c.employment_basis.replaceAll('_', ' ')})</div>
                                                <div className="muted">{Number(c.working_hours_per_week)} hrs/wk · {c.working_days_per_week} days/wk</div>
                                            </td>
                                            <td className="hide-sm font-mono text-[12.5px]">
                                                {c.start_bs_date} → {c.end_bs_date || 'Ongoing'}
                                            </td>
                                            <td className="r m-end bold font-mono">
                                                <div>{formatMoney(c.monthly_gross_salary)}</div>
                                                {c.total_contract_value && (
                                                    <div className="muted text-[11.5px]">Total: {formatMoney(c.total_contract_value)}</div>
                                                )}
                                            </td>
                                            <td className="m-tag">
                                                <span className={`pill ${c.status === 'active' ? 'pill--good' : 'pill--neutral'}`}>{c.status}</span>
                                                {c.attachments?.map((att) => (
                                                    <button
                                                        key={att.id}
                                                        type="button"
                                                        onClick={() => downloadAttachment(att.id, att.file_name)}
                                                        className="block text-[11.5px] underline mt-1"
                                                    >
                                                        {att.file_name}
                                                    </button>
                                                ))}
                                            </td>
                                            <td className="r m-act">
                                                <div className="flex justify-end flex-wrap gap-1.5">
                                                    {canManage && (
                                                        <button type="button" onClick={() => startEditContract(c)} className="btn btn--sm">
                                                            Edit
                                                        </button>
                                                    )}
                                                    <button type="button" onClick={() => openContractDoc(c.id)} className="btn btn--sm">
                                                        <FileText className="w-3.5 h-3.5" /> Print Agreement
                                                    </button>
                                                    {canManage && (
                                                        <>
                                                            <label className="btn btn--sm cursor-pointer">
                                                                <Upload className="w-3.5 h-3.5" /> Signed PDF
                                                                <input
                                                                    type="file"
                                                                    className="hidden"
                                                                    onChange={(e) => uploadAttachment('employment_contract', c.id, e.target.files?.[0])}
                                                                />
                                                            </label>
                                                            <button type="button" onClick={() => deleteContract(c)} className="btn btn--sm">
                                                                Delete
                                                            </button>
                                                        </>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </>
            )}

            {tab === 'rules' && (
                <div className="space-y-6">
                    <section className="card card--flush">
                        <div className="p-4 border-b border-[var(--line)]">
                            <h2 className="text-[15px] font-semibold">Configurable Nepal Employment Income Tax Slabs (Fiscal-Year Scoped)</h2>
                            <p className="text-[12.5px] muted">Zero hardcoded tax rates — PayrollTaxCalculatorService reads these rows dynamically per Fiscal Year.</p>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>FY</th>
                                        <th>Slab</th>
                                        <th className="r">From (NPR)</th>
                                        <th className="r">To (NPR)</th>
                                        <th className="r">Rate %</th>
                                        <th>SST Rule</th>
                                        <th className="r">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {slabs.map((s) => (
                                        <tr key={s.id}>
                                            <td className="font-mono">{s.fiscal_year?.code}</td>
                                            <td>{s.slab_name}</td>
                                            <td className="r font-mono">{formatMoney(s.min_amount)}</td>
                                            <td className="r font-mono">{s.max_amount ? formatMoney(s.max_amount) : 'No Cap'}</td>
                                            <td className="r bold font-mono">{Number(s.rate_percent)}%</td>
                                            <td>
                                                <span className={`pill ${s.is_sst_slab ? 'pill--warn' : 'pill--neutral'}`}>
                                                    {s.is_sst_slab ? '1% SST (Waived if SSF enrolled)' : 'Normal Slab'}
                                                </span>
                                            </td>
                                            <td className="r">
                                                {canManage && (
                                                    <button type="button" onClick={() => updateSlabRate(s)} className="btn btn--sm">
                                                        Edit Rate
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section className="card card--flush">
                        <div className="p-4 border-b border-[var(--line)]">
                            <h2 className="text-[15px] font-semibold">Configurable SSF, PF/Gratuity, OT & Labour Act Statutory Parameters</h2>
                        </div>
                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th>FY</th>
                                        <th className="r">SSF (Emp / Empr)</th>
                                        <th className="r">PF / Gratuity</th>
                                        <th className="r">OT Multiplier</th>
                                        <th className="r">Female Rebate</th>
                                        <th className="r">Min Monthly / Part-Time Hr</th>
                                        <th className="r">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {configs.map((cfg) => (
                                        <tr key={cfg.id}>
                                            <td className="font-mono bold">{cfg.fiscal_year?.code}</td>
                                            <td className="r font-mono">
                                                {Number(cfg.ssf_employee_rate)}% / {Number(cfg.ssf_employer_rate)}%
                                            </td>
                                            <td className="r font-mono">
                                                {Number(cfg.pf_employee_rate)}%+{Number(cfg.pf_employer_rate)}% / {Number(cfg.gratuity_rate)}%
                                            </td>
                                            <td className="r font-mono">{Number(cfg.overtime_multiplier)}x</td>
                                            <td className="r font-mono">{Number(cfg.female_tax_rebate_percent)}%</td>
                                            <td className="r font-mono text-[12px]">
                                                {formatMoney(Number(cfg.min_monthly_basic_npr) + Number(cfg.min_monthly_allowance_npr))} · {formatMoney(cfg.min_hourly_part_time_npr)}/hr
                                            </td>
                                            <td className="r">
                                                {canManage && (
                                                    <button type="button" onClick={() => updateStatutoryRates(cfg)} className="btn btn--sm">
                                                        Edit SSF %
                                                    </button>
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

            {/* Multi-employer Tax Declaration Modal */}
            {declEmployee && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50">
                    <form onSubmit={submitDeclaration} className="card max-w-lg w-full space-y-4">
                        <div className="flex items-center justify-between">
                            <h3 className="text-[16px] font-semibold">Tax Declaration — {declEmployee.full_name}</h3>
                            <button type="button" onClick={() => setDeclEmployee(null)} className="btn btn--sm">
                                Close
                            </button>
                        </div>
                        <p className="text-[12.5px] muted">
                            Record annual income & tax deducted from other employers so Enova computes the true incremental marginal tax bracket instead of flat 1%.
                        </p>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                            <div>
                                <label className="field-label">Fiscal Year *</label>
                                <select
                                    required
                                    value={declForm.fiscal_year_id}
                                    onChange={(e) => setDeclForm({ ...declForm, fiscal_year_id: e.target.value })}
                                    className="select"
                                >
                                    <option value="">Select fiscal year...</option>
                                    {fiscalYears.map((fy) => (
                                        <option key={fy.id} value={fy.id}>
                                            FY {fy.code}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="field-label">Declaration Date *</label>
                                <DualDateInput value={declForm.declaration_date} onChange={(v) => setDeclForm({ ...declForm, declaration_date: v })} />
                            </div>
                            <div>
                                <label className="field-label">Other Employer Annual Income (NPR)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    placeholder="e.g. 500000.00"
                                    value={declForm.other_employer_annual_income_npr}
                                    onChange={(e) => setDeclForm({ ...declForm, other_employer_annual_income_npr: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                            <div>
                                <label className="field-label">Other Employer Tax Deducted (NPR)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    placeholder="e.g. 5000.00"
                                    value={declForm.other_employer_tax_deducted_npr}
                                    onChange={(e) => setDeclForm({ ...declForm, other_employer_tax_deducted_npr: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                            <div>
                                <label className="field-label">Approved Retirement Deduction (NPR)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    placeholder="e.g. 0.00"
                                    value={declForm.approved_retirement_deduction_npr}
                                    onChange={(e) => setDeclForm({ ...declForm, approved_retirement_deduction_npr: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                            <div>
                                <label className="field-label">Life Insurance Deduction (max 40k)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    placeholder="e.g. 0.00 (max 40000)"
                                    value={declForm.life_insurance_deduction_npr}
                                    onChange={(e) => setDeclForm({ ...declForm, life_insurance_deduction_npr: e.target.value })}
                                    className="input font-mono"
                                />
                            </div>
                        </div>
                        <label className="flex items-center gap-2 text-[13px]">
                            <input
                                type="checkbox"
                                checked={declForm.claim_female_rebate}
                                onChange={(e) => setDeclForm({ ...declForm, claim_female_rebate: e.target.checked })}
                            />
                            <span>Apply 10% Female Employment Income Rebate (sole employment income)</span>
                        </label>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setDeclEmployee(null)} className="btn">
                                Cancel
                            </button>
                            <button type="submit" className="btn btn--primary">
                                Save Declaration
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Printable Employment Agreement Modal */}
            {contractDoc && (
                <div className="fixed inset-0 bg-black/50 flex items-center justify-center p-4 z-50 overflow-y-auto">
                    <div className="card max-w-2xl w-full space-y-4">
                        <div className="flex items-center justify-between border-b border-[var(--line)] pb-3">
                            <div>
                                <h3 className="text-[17px] font-semibold">Employment Agreement — {contractDoc.contract.contract_number}</h3>
                                <p className="text-[12.5px] muted">{contractDoc.company?.legal_name} (PAN: {contractDoc.company?.pan_number})</p>
                            </div>
                            <div className="flex gap-2">
                                <button type="button" onClick={() => window.print()} className="btn btn--sm btn--primary">
                                    <Printer className="w-3.5 h-3.5" /> Print
                                </button>
                                <button type="button" onClick={() => setContractDoc(null)} className="btn btn--sm">
                                    Close
                                </button>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3 text-[13px]">
                            <div><strong>Employee:</strong> {contractDoc.employee.full_name} ({contractDoc.employee.employee_code})</div>
                            <div><strong>PAN / SSF:</strong> {contractDoc.employee.pan_number || 'N/A'} / {contractDoc.employee.ssf_registration_status}</div>
                            <div><strong>Employment Type:</strong> {contractDoc.contract.employment_type.replaceAll('_', ' ')} ({contractDoc.contract.employment_basis.replaceAll('_', ' ')})</div>
                            <div><strong>Job Title:</strong> {contractDoc.contract.job_title}</div>
                            <div><strong>Duration:</strong> {contractDoc.contract.start_bs_date} to {contractDoc.contract.end_bs_date || 'Ongoing'}</div>
                            <div><strong>Schedule:</strong> {Number(contractDoc.contract.working_hours_per_week)} hrs/week ({contractDoc.contract.working_days_per_week} days/week)</div>
                            <div><strong>Monthly Gross Salary:</strong> {formatMoney(contractDoc.contract.monthly_gross_salary)}</div>
                            <div><strong>Total Contract Value:</strong> {contractDoc.contract.total_contract_value ? formatMoney(contractDoc.contract.total_contract_value) : '—'}</div>
                        </div>
                        {contractDoc.contract.responsibilities && (
                            <div className="text-[13px]">
                                <strong>Responsibilities & Supervision:</strong>
                                <p className="mt-1 muted">{contractDoc.contract.responsibilities}</p>
                            </div>
                        )}
                        <div className="alert alert--info text-[12px] space-y-1">
                            {contractDoc.legal_notices.map((n, i) => (
                                <div key={i}>• {n}</div>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
