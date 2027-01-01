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

/** A company of the signed-in person. The id is the public id, which X-Company and links use. */
export interface CompanyOption {
    id: string;
    name: string;
    designation: string | null;
}

/** The open company. Every member sees these details, also without the permission to view the settings. */
export interface SessionCompany {
    id: string;
    company_name: string;
    legal_name: string | null;
    pan_number: string | null;
    vat_number: string | null;
    active_fiscal_year: { id: number; code: string; start_date: string; end_date: string } | null;
    /** Null for a company without limits, which is every company of a server that is not a cloud service. */
    plan: CompanyPlan | null;
}

/** "waiting" and "refused" keep the books closed. "ended" lets people read them, but not change them. */
export interface CompanyPlan {
    state: 'waiting' | 'refused' | 'open' | 'ended';
    ends_on: string | null;
    /** 0 on the last day. */
    days_left: number | null;
    refusal_reason: string | null;
    contact_email: string | null;
}

export type PlanPeriod = 'monthly' | 'yearly';

/** A deposit slip, as the company and the operator see it. */
export interface PlanPayment {
    id: string;
    period: PlanPeriod;
    amount: string;
    status: 'waiting' | 'approved' | 'refused';
    refusal_reason: string | null;
    paid_until: string | null;
    created_at: string;
}

/** Prices and payment details that the operator of a cloud server enters. */
export interface CloudSettings {
    operator_name: string | null;
    contact_email: string | null;
    monthly_price: string | null;
    yearly_price: string | null;
    bank_name: string | null;
    bank_branch: string | null;
    account_name: string | null;
    account_number: string | null;
    has_qr: boolean;
}

export interface OperatorCompany {
    id: string;
    name: string;
    pan_number: string | null;
    city: string | null;
    administrators: { name: string; email: string }[];
    state: CompanyPlan['state'];
    ends_on: string | null;
    refusal_reason: string | null;
    created_at: string;
}

export interface OperatorPayment extends PlanPayment {
    company_name: string;
}

export interface Page<T> {
    data: T[];
    current_page: number;
    last_page: number;
}

/** Roles, permissions, phone and designation of the user belong to the open company. */
export interface Session {
    user: User;
    company: SessionCompany | null;
    companies: CompanyOption[];
    can_create_company: boolean;
    /** True for the person who runs this cloud server. */
    is_operator: boolean;
}

export interface SignedInSession extends Session {
    token: string;
}

/** A person as the user list of one company shows them. */
export interface CompanyPerson {
    id: number;
    name: string;
    email: string | null;
    phone: string | null;
    designation: string | null;
    is_active: boolean;
    can_manage_login: boolean;
    roles: Role[];
    created_at: string;
}

export interface OpenInvitation {
    id: number;
    email: string;
    roles: string[];
    designation: string | null;
    expires_at: string;
    invited_by: { id: number; name: string } | null;
}

/** The link is in this answer only. The server keeps no readable copy of it. */
export interface NewInvitation {
    id: number;
    email: string;
    url: string;
    expires_at: string;
    email_sent: boolean;
}

export interface PublicInvitation {
    company_name: string;
    email: string;
    designation: string | null;
    status: 'open' | 'expired' | 'used' | 'cancelled';
    expires_at: string;
}

/** What the link in a signup email proves. */
export interface ConfirmedSignup {
    email: string;
    has_login: boolean;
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
    ird_reminders_enabled?: boolean;
    ird_reminder_bs_days?: number[] | null;
    ird_reminder_notify_roles?: boolean;
    ird_reminder_emails?: string | null;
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

export interface ExchangeRate {
    id: number;
    from_currency: string;
    to_currency: string;
    rate: string;
    effective_date: string;
}

export interface CurrencyList {
    currencies: Currency[];
    exchange_rates: ExchangeRate[];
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

export interface BillShareRecord {
    id: number;
    attachment_id: number;
    sales_invoice_id: number | null;
    shared_bill_id: number | null;
    client_id: number | null;
    recipient_name: string | null;
    recipient_email: string | null;
    share_token: string;
    require_email_otp: boolean;
    expires_at: string | null;
    revoked_at: string | null;
    view_count: number;
    download_count: number;
    last_viewed_at: string | null;
    status?: 'active' | 'expired' | 'revoked';
    share_url?: string;
}

export interface AttachmentRecord {
    id: number;
    file_name: string;
    mime_type: string | null;
    size_bytes: number;
    uploaded_by: number | null;
    created_at: string;
    bill_shares?: BillShareRecord[];
}

export interface SharedBillRecord {
    id: number;
    title: string;
    reference_no: string | null;
    bill_date: string | null;
    bs_date: string | null;
    bs_period: string | null;
    client_id: number | null;
    recipient_name: string;
    recipient_email: string | null;
    amount_npr: string | null;
    notes: string | null;
    client?: { id: number; code: string; name: string; email: string | null } | null;
    creator?: { id: number; name: string } | null;
    attachments?: AttachmentRecord[];
    can_delete: boolean;
}

export interface BillArchiveRow {
    attachment_id: number;
    source_type: 'sales_invoice' | 'purchase_invoice' | 'shared_bill';
    source_label: string;
    entity_id: number;
    title: string;
    reference_no: string | null;
    party_name: string;
    party_email: string | null;
    bill_date: string | null;
    bs_date: string | null;
    bs_period: string | null;
    amount_npr: string | null;
    doc_status: string;
    file_name: string;
    mime_type: string | null;
    size_bytes: number;
    uploaded_by: string | null;
    uploaded_at: string | null;
    can_share: boolean;
    can_delete: boolean;
    latest_share: {
        id: number;
        status: 'active' | 'expired' | 'revoked';
        share_url: string;
        recipient_name: string | null;
        recipient_email: string | null;
        require_email_otp: boolean;
        expires_at: string | null;
        revoked_at: string | null;
        view_count: number;
        download_count: number;
        last_viewed_at: string | null;
    } | null;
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
    benefits_tax_npr: string;
    final_payable_amount_npr: string;
    final_payment_date: string | null;
    status: 'approved' | 'paid';
    employee?: Employee;
    contract?: EmploymentContract;
    journal_entry?: { id: number; entry_number: string } | null;
    payment_journal_entry?: { id: number; entry_number: string } | null;
}

export interface IrdFlagItem {
    code: string;
    severity: 'info' | 'warning' | 'error';
    message: string;
}

export interface ExpenseClaimItemRow {
    id: number;
    expense_claim_id: number;
    expense_date: string;
    bs_date: string;
    vat_period: string;
    expense_account_id: number;
    vendor_id: number | null;
    vendor_name: string;
    vendor_pan: string | null;
    vendor_invoice_no: string | null;
    invoice_type: 'full_tax_invoice' | 'abbreviated_tax_invoice' | 'pan_bill' | 'no_bill';
    buyer_pan_matches_company: boolean;
    payment_method_by_claimant: 'bank_transfer' | 'card_wallet' | 'cheque' | 'cash';
    cash_exception_reason: string | null;
    is_personal_expense: boolean;
    description: string;
    subtotal_npr: string;
    tax_rate_id: number | null;
    tax_rate_snapshot: string;
    vat_amount_npr: string;
    vat_claimability: 'full' | 'partial' | 'none';
    claimable_ratio_snapshot: string;
    claimable_vat_npr: string;
    non_claimable_vat_npr: string;
    tds_category_id: number | null;
    tds_rate_snapshot: string;
    tds_amount_npr: string;
    gross_amount_npr: string;
    net_reimbursable_npr: string;
    is_tax_deductible: boolean;
    ird_flags: IrdFlagItem[] | null;
    expense_account?: { id: number; code: string; name: string } | null;
    vendor?: { id: number; code: string; name: string; pan_number: string | null } | null;
    tax_rate?: { id: number; code: string; name: string; rate: string } | null;
    tds_category?: { id: number; code: string; name: string; section_ref: string; rate: string } | null;
}

export interface ExpenseClaimSettlementRow {
    id: number;
    settlement_number: string;
    expense_claim_id: number;
    bank_account_id: number;
    settlement_date: string;
    bs_date: string;
    vat_period: string;
    payment_method: 'bank_transfer' | 'cheque' | 'connectips' | 'cash';
    reference_no: string | null;
    amount_npr: string;
    status: 'posted' | 'reversed';
    bank_account?: { id: number; account_name: string; is_cash: boolean } | null;
    journal_entry?: { id: number; entry_number: string } | null;
}

export interface ExpenseClaimRow {
    id: number;
    claim_number: string;
    claim_type: 'employee_reimbursement' | 'director_personal_payment';
    employee_id: number | null;
    claimant_name: string;
    claimant_pan: string | null;
    claim_date: string;
    bs_date: string;
    vat_period: string;
    title: string;
    director_fund_source: 'personal_bank_transfer' | 'personal_card_or_wallet' | 'personal_cash' | null;
    director_payment_ref: string | null;
    taxable_amount_npr: string;
    exempt_amount_npr: string;
    input_vat_total_npr: string;
    claimable_vat_amount_npr: string;
    non_claimable_vat_amount_npr: string;
    tds_amount_npr: string;
    gross_amount_npr: string;
    net_reimbursable_npr: string;
    settled_amount_npr: string;
    status: 'draft' | 'approved' | 'partially_settled' | 'settled' | 'reversed';
    has_ird_warnings: boolean;
    ird_compliance_summary: {
        non_deductible_add_back_npr?: string;
        warning_count?: number;
        flags?: string[];
    } | null;
    employee?: { id: number; employee_code: string; full_name: string; pan_number: string | null } | null;
    journal_entry?: { id: number; entry_number: string; status: string } | null;
    items: ExpenseClaimItemRow[];
    settlements: ExpenseClaimSettlementRow[];
    attachments?: AttachmentRecord[];
}

export interface BankStatementLineRow {
    id: number;
    bank_statement_id: number;
    line_number: number;
    transaction_date: string;
    bs_date: string;
    reference_no: string | null;
    description: string;
    debit_amount: string;
    credit_amount: string;
    running_balance: string | null;
    match_status: 'unmatched' | 'matched' | 'adjusted' | 'ignored';
    matched_journal_line_id: number | null;
    explanation: string | null;
    matched_journal_line?: {
        id: number;
        debit_npr: string;
        credit_npr: string;
        journal_entry?: { id: number; entry_number: string; entry_date: string; bs_date: string } | null;
    } | null;
}

export interface BankStatementRow {
    id: number;
    statement_number: string;
    bank_account_id: number;
    from_date: string;
    to_date: string;
    from_bs_date: string;
    to_bs_date: string;
    opening_balance: string;
    closing_balance: string;
    status: 'open' | 'reconciled';
    bank_account?: {
        id: number;
        account_name: string;
        bank_name: string | null;
        currency_code: string;
        coa_account?: { id: number; code: string; name: string } | null;
    } | null;
    lines: BankStatementLineRow[];
    attachments?: AttachmentRecord[];
}

export interface FixedAssetRow {
    id: number;
    asset_code: string;
    name: string;
    tax_pool: 'A' | 'B' | 'C' | 'D' | 'E';
    asset_account_id: number;
    acquisition_date: string;
    bs_date: string;
    vat_period: string;
    fiscal_year_id: number;
    cost_npr: string;
    salvage_value_npr: string;
    useful_life_years: string;
    absorption_thirds: number;
    accumulated_accounting_dep_npr: string;
    disposal_date: string | null;
    disposal_bs_date: string | null;
    disposal_proceeds_npr: string;
    status: 'active' | 'disposed';
    asset_account?: { id: number; code: string; name: string } | null;
    fiscal_year?: { id: number; code: string } | null;
}

export interface Schedule2PoolRow {
    pool: 'A' | 'B' | 'C' | 'D' | 'E';
    label: string;
    method: string;
    normal_rate_percent: string;
    effective_rate_percent: string;
    opening_wdv_npr: string;
    prior_unabsorbed_npr: string;
    total_additions_npr: string;
    absorbed_additions_npr: string;
    unabsorbed_additions_npr: string;
    disposal_proceeds_npr: string;
    depreciation_base_npr: string;
    balancing_charge_income_npr: string;
    terminal_balancing_allowance_npr: string;
    tax_depreciation_npr: string;
    closing_wdv_npr: string;
    repair_actual_npr: string;
    repair_7_percent_limit_npr: string;
    allowable_repair_npr: string;
    excess_repair_capitalized_npr: string;
    next_year_opening_base_npr: string;
}
