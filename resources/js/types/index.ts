export interface Role {
    id: number;
    name: string;
    slug: string;
}

export interface User {
    id: number;
    name: string;
    email: string;
    phone?: string | null;
    designation?: string | null;
    is_active: boolean;
    roles: Role[];
    permissions: string[];
}

export interface FiscalPeriod {
    id: number;
    fiscal_year_id: number;
    sequence: number;
    bs_year: number;
    bs_month: number;
    month_name: string;
    period_code: string;
    start_date: string;
    end_date: string;
    vat_due_date: string;
    is_closed: boolean;
    is_vat_locked: boolean;
}

export interface FiscalYear {
    id: number;
    code: string;
    name: string;
    start_bs_year: number;
    start_date: string;
    end_date: string;
    start_bs_date: string;
    end_bs_date: string;
    is_active: boolean;
    is_closed: boolean;
    periods?: FiscalPeriod[];
}

export interface CompanySetting {
    id: number;
    company_name: string;
    legal_name: string;
    pan_number: string | null;
    vat_number: string | null;
    registration_number: string | null;
    ird_office_name: string | null;
    address_line_1: string | null;
    address_line_2: string | null;
    city: string;
    province: string;
    country: string;
    phone: string | null;
    email: string | null;
    website: string | null;
    base_currency_code: string;
    vat_filing_frequency: 'monthly' | 'trimester';
    default_vat_rate: string;
    active_fiscal_year_id: number | null;
    active_fiscal_year?: FiscalYear | null;
    quotation_prefix: string;
    sales_invoice_prefix: string;
    purchase_invoice_prefix: string;
    credit_note_prefix: string;
    debit_note_prefix: string;
    payment_prefix: string;
    journal_entry_prefix: string;
    ird_compliance_disclaimer: string | null;
}

export interface TaxRate {
    id: number;
    code: string;
    name: string;
    tax_type: 'vat_standard' | 'vat_zero' | 'vat_exempt';
    rate: string;
    effective_from: string;
    effective_to: string | null;
    fiscal_year_id: number | null;
    fiscal_year?: { id: number; code: string } | null;
    is_default_sales: boolean;
    is_default_purchase: boolean;
    is_active: boolean;
    description: string | null;
}

export interface TdsCategory {
    id: number;
    code: string;
    name: string;
    section_ref: string;
    rate: string;
    threshold_amount: string;
    applies_to: 'vendor' | 'client' | 'both';
    effective_from: string;
    effective_to: string | null;
    fiscal_year_id: number | null;
    fiscal_year?: { id: number; code: string } | null;
    is_active: boolean;
    description: string | null;
}

export interface Currency {
    id: number;
    code: string;
    name: string;
    symbol: string;
    decimal_places: number;
    is_base: boolean;
    is_active: boolean;
}

export interface Client {
    id: number;
    code: string;
    name: string;
    client_type: 'domestic_b2b' | 'domestic_b2c' | 'foreign_export';
    pan_number: string | null;
    vat_number: string | null;
    email: string | null;
    phone: string | null;
    contact_person: string | null;
    address: string | null;
    city: string | null;
    country: string;
    currency_code: string;
    payment_terms_days: number;
    is_active: boolean;
    notes: string | null;
}

export interface Vendor {
    id: number;
    code: string;
    name: string;
    vendor_type: 'local_vat' | 'local_pan' | 'non_resident' | 'government';
    is_vat_registered: boolean;
    is_non_resident: boolean;
    pan_number: string | null;
    vat_number: string | null;
    default_tds_category_id: number | null;
    default_tds_category?: { id: number; code: string; name: string; rate: string } | null;
    email: string | null;
    phone: string | null;
    contact_person: string | null;
    address: string | null;
    city: string | null;
    country: string;
    currency_code: string;
    payment_terms_days: number;
    is_active: boolean;
    notes: string | null;
}

export interface Account {
    id: number;
    code: string;
    name: string;
    type: 'asset' | 'liability' | 'equity' | 'revenue' | 'expense';
    sub_type: string | null;
    normal_balance: 'debit' | 'credit';
    parent_id: number | null;
    is_system: boolean;
    is_control_account: boolean;
    is_active: boolean;
    description: string | null;
}

export interface BankAccount {
    id: number;
    account_name: string;
    bank_name: string | null;
    account_number: string | null;
    branch: string | null;
    swift_code: string | null;
    currency_code: string;
    coa_account_id: number;
    coa_account?: { id: number; code: string; name: string };
    is_cash: boolean;
    opening_balance: string;
    is_active: boolean;
}

export interface Item {
    id: number;
    sku: string;
    name: string;
    item_type: 'service' | 'product';
    unit: string;
    default_sale_price: string;
    default_purchase_price: string;
    default_sales_tax_rate_id: number | null;
    default_purchase_tax_rate_id: number | null;
    default_vat_claimability: 'full' | 'partial' | 'none';
    default_claimable_ratio: string;
    revenue_account_id: number | null;
    expense_account_id: number | null;
    is_active: boolean;
    description: string | null;
}

export interface AttachmentRecord {
    id: number;
    file_name: string;
    mime_type: string | null;
    size_bytes: number;
    created_at: string;
}

export interface EmployeeTaxDeclaration {
    id: number;
    employee_id: number;
    fiscal_year_id: number;
    fiscal_year?: { id: number; code: string; name: string } | null;
    other_employer_annual_income_npr: string;
    other_employer_tax_deducted_npr: string;
    approved_retirement_deduction_npr: string;
    life_insurance_deduction_npr: string;
    claim_female_rebate: boolean;
    declaration_date: string;
    notes: string | null;
}

export interface EmploymentContract {
    id: number;
    contract_number: string;
    employee_id: number;
    employee?: Employee;
    employment_type: 'full_time' | 'part_time' | 'time_based' | 'contract_based' | 'work_based';
    employment_basis: 'monthly_salary' | 'time_based' | 'hourly' | 'work_based';
    job_title: string;
    department: string | null;
    responsibilities: string | null;
    start_date: string;
    start_bs_date: string;
    end_date: string | null;
    end_bs_date: string | null;
    working_hours_per_week: string;
    working_days_per_week: number;
    payment_frequency: 'monthly' | 'biweekly' | 'milestone';
    monthly_gross_salary: string;
    basic_salary: string;
    allowance_amount: string;
    hourly_rate: string;
    total_contract_value: string | null;
    apply_ssf: boolean;
    apply_pf_gratuity: boolean;
    festival_allowance_eligible: boolean;
    employer_bears_tax: boolean;
    salary_expense_account_id: number;
    salary_expense_account?: { id: number; code: string; name: string } | null;
    terms_summary: string | null;
    status: 'draft' | 'active' | 'completed' | 'terminated';
    attachments?: AttachmentRecord[];
}

export interface Employee {
    id: number;
    employee_code: string;
    full_name: string;
    gender: 'male' | 'female' | 'other';
    marital_status: 'single' | 'married';
    email: string | null;
    phone: string | null;
    permanent_address: string | null;
    temporary_address: string | null;
    national_id_number: string | null;
    pan_number: string | null;
    is_pan_registered: boolean;
    is_vat_registered: boolean;
    ssf_number: string | null;
    ssf_registration_status: 'not_registered' | 'enrolled_enova' | 'enrolled_other_employer' | 'exempt_pending_review';
    ssf_enrolled_other_employer: boolean;
    bank_name: string | null;
    bank_account_number: string | null;
    bank_branch: string | null;
    emergency_contact_name: string | null;
    emergency_contact_relation: string | null;
    emergency_contact_phone: string | null;
    employment_status: 'active' | 'on_leave' | 'completed' | 'terminated';
    notes: string | null;
    contracts?: EmploymentContract[];
    tax_declarations?: EmployeeTaxDeclaration[];
    attachments?: AttachmentRecord[];
}

export interface PayrollTaxSlab {
    id: number;
    fiscal_year_id: number;
    fiscal_year?: { id: number; code: string; name: string } | null;
    slab_order: number;
    slab_name: string;
    min_amount: string;
    max_amount: string | null;
    rate_percent: string;
    is_sst_slab: boolean;
    effective_from: string;
    is_active: boolean;
}

export interface PayrollStatutoryConfig {
    id: number;
    fiscal_year_id: number;
    fiscal_year?: { id: number; code: string; name: string } | null;
    code: string;
    ssf_employee_rate: string;
    ssf_employer_rate: string;
    pf_employee_rate: string;
    pf_employer_rate: string;
    gratuity_rate: string;
    festival_allowance_months: string;
    overtime_multiplier: string;
    female_tax_rebate_percent: string;
    part_time_hours_threshold_weekly: string;
    min_monthly_basic_npr: string;
    min_monthly_allowance_npr: string;
    min_hourly_part_time_npr: string;
    is_active: boolean;
}

export interface AttendanceLogRow {
    id: number;
    employee_id: number;
    employment_contract_id: number;
    work_date: string;
    bs_date: string;
    bs_period: string;
    hours_worked: string;
    overtime_hours: string;
    status: 'present' | 'leave_annual' | 'leave_sick' | 'leave_unpaid' | 'absent' | 'holiday';
    task_notes: string | null;
    approval_status: 'pending' | 'approved' | 'rejected';
    employee?: { id: number; employee_code: string; full_name: string } | null;
    contract?: { id: number; contract_number: string } | null;
    approver?: { id: number; name: string } | null;
}

export interface PayrollItemRow {
    id: number;
    payroll_run_id: number;
    employee_id: number;
    employment_contract_id: number;
    days_worked: number;
    regular_hours_worked: string;
    overtime_hours_worked: string;
    basic_salary_npr: string;
    allowance_npr: string;
    overtime_pay_npr: string;
    festival_allowance_npr: string;
    gross_salary_npr: string;
    employee_ssf_npr: string;
    employer_ssf_npr: string;
    employee_pf_npr: string;
    employer_pf_gratuity_npr: string;
    employer_bears_tax?: boolean;
    target_net_npr?: string | null;
    annualized_taxable_income_npr: string;
    other_employer_income_snapshot_npr: string;
    tax_calculation_snapshot: Record<string, unknown> | null;
    income_tax_tds_npr: string;
    net_salary_payable_npr: string;
    paid_amount_npr: string;
    outstanding_amount_npr: string;
    payment_status: 'unpaid' | 'partially_paid' | 'paid';
    employee?: Employee;
    contract?: EmploymentContract;
    payments?: {
        id: number;
        payment_number: string;
        payment_date: string;
        amount_npr: string;
        payment_method: string;
        reference_no: string | null;
        status?: string;
    }[];
}

export interface PayrollRunRow {
    id: number;
    payroll_number: string;
    fiscal_year_id: number;
    fiscal_period_id: number;
    bs_period: string;
    run_date: string;
    bs_date: string;
    status: 'draft' | 'approved' | 'partially_paid' | 'paid' | 'reversed';
    total_gross_npr: string;
    total_employee_deductions_npr: string;
    total_tax_deducted_npr: string;
    total_employer_ssf_npr: string;
    total_employer_pf_gratuity_npr: string;
    total_net_payable_npr: string;
    total_paid_npr: string;
    journal_entry?: { id: number; entry_number: string } | null;
    fiscal_period?: { id: number; period_code: string; month_name: string } | null;
    items?: PayrollItemRow[];
}

export interface PayrollDepositRow {
    id: number;
    fiscal_year_id: number;
    bs_period: string;
    deposit_type: 'income_tax_tds' | 'ssf' | 'pf_gratuity';
    amount_npr: string;
    deposit_date: string;
    bs_date: string;
    voucher_or_etds_ref: string;
    filing_reference: string | null;
    bank_account?: { id: number; bank_name: string; account_name: string } | null;
    journal_entry?: { id: number; entry_number: string } | null;
    attachments?: AttachmentRecord[];
}

export interface FinalSettlementRow {
    id: number;
    settlement_number: string;
    employee_id: number;
    employment_contract_id: number;
    settlement_date: string;
    bs_date: string;
    total_salary_earned_npr: string;
    total_salary_paid_npr: string;
    outstanding_salary_npr: string;
    total_tax_deducted_npr: string;
    total_employee_ssf_npr: string;
    total_employer_ssf_npr: string;
    festival_allowance_due_npr: string;
    leave_encashment_npr: string;
    other_statutory_dues_npr: string;
    final_payable_amount_npr: string;
    final_payment_date: string | null;
    status: 'approved' | 'paid';
    employee?: Employee;
    contract?: EmploymentContract;
    journal_entry?: { id: number; entry_number: string } | null;
    payment_journal_entry?: { id: number; entry_number: string } | null;
}
