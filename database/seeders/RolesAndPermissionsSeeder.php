<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Database\Seeder;

/**
 * The list of permissions, which all companies share, and the four roles of each company. Both come
 * from the code. Run it again after an update that brings new permissions: it only adds.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        ['slug' => 'users.view', 'name' => 'View Users & Roles', 'module' => 'auth'],
        ['slug' => 'users.manage', 'name' => 'Manage Users & Roles', 'module' => 'auth'],
        ['slug' => 'settings.view', 'name' => 'View Company Settings', 'module' => 'settings'],
        ['slug' => 'settings.manage', 'name' => 'Manage Company Settings', 'module' => 'settings'],
        ['slug' => 'fiscal_years.view', 'name' => 'View Fiscal Years', 'module' => 'settings'],
        ['slug' => 'fiscal_years.manage', 'name' => 'Manage Fiscal Years', 'module' => 'settings'],
        ['slug' => 'taxes.view', 'name' => 'View Tax & TDS Config', 'module' => 'tax'],
        ['slug' => 'taxes.manage', 'name' => 'Manage Tax & TDS Config', 'module' => 'tax'],
        ['slug' => 'clients.view', 'name' => 'View Clients', 'module' => 'contacts'],
        ['slug' => 'clients.manage', 'name' => 'Manage Clients', 'module' => 'contacts'],
        ['slug' => 'vendors.view', 'name' => 'View Vendors', 'module' => 'contacts'],
        ['slug' => 'vendors.manage', 'name' => 'Manage Vendors', 'module' => 'contacts'],
        ['slug' => 'items.view', 'name' => 'View Products & Services', 'module' => 'catalog'],
        ['slug' => 'items.manage', 'name' => 'Manage Products & Services', 'module' => 'catalog'],
        ['slug' => 'accounts.view', 'name' => 'View Chart of Accounts & Banks', 'module' => 'accounting'],
        ['slug' => 'accounts.manage', 'name' => 'Manage Chart of Accounts & Banks', 'module' => 'accounting'],
        ['slug' => 'journals.view', 'name' => 'View Journal Entries & Ledger', 'module' => 'accounting'],
        ['slug' => 'journals.create', 'name' => 'Create Draft Journal Entries', 'module' => 'accounting'],
        ['slug' => 'journals.post', 'name' => 'Post Journal Entries', 'module' => 'accounting'],
        ['slug' => 'journals.reverse', 'name' => 'Reverse Posted Journal Entries', 'module' => 'accounting'],
        ['slug' => 'sales.view', 'name' => 'View Quotations & Sales Invoices', 'module' => 'sales'],
        ['slug' => 'sales.create', 'name' => 'Create Quotations, Invoices & Credit Notes', 'module' => 'sales'],
        ['slug' => 'sales.post', 'name' => 'Post Sales Invoices & Credit Notes', 'module' => 'sales'],
        ['slug' => 'sales.reverse', 'name' => 'Reverse Posted Sales Invoices', 'module' => 'sales'],
        ['slug' => 'purchases.view', 'name' => 'View Purchase Bills & Expenses', 'module' => 'purchases'],
        ['slug' => 'purchases.create', 'name' => 'Create Purchase Bills, Expenses & Debit Notes', 'module' => 'purchases'],
        ['slug' => 'purchases.post', 'name' => 'Post Purchase Bills & Debit Notes', 'module' => 'purchases'],
        ['slug' => 'purchases.reverse', 'name' => 'Reverse Posted Purchase Bills', 'module' => 'purchases'],
        ['slug' => 'payments.view', 'name' => 'View Payments & Receipts', 'module' => 'treasury'],
        ['slug' => 'payments.create', 'name' => 'Create Payments & Receipts', 'module' => 'treasury'],
        ['slug' => 'payments.post', 'name' => 'Post Payments & Receipts', 'module' => 'treasury'],
        ['slug' => 'payments.reverse', 'name' => 'Reverse Posted Payments', 'module' => 'treasury'],
        ['slug' => 'tds.view', 'name' => 'View TDS Registers', 'module' => 'tax'],
        ['slug' => 'tds.manage', 'name' => 'Settle & Verify TDS Entries', 'module' => 'tax'],
        ['slug' => 'vat_reports.view', 'name' => 'View VAT Schedules 7/8/9/10', 'module' => 'tax'],
        ['slug' => 'vat_reports.finalize', 'name' => 'Finalize Schedule 10 VAT Return', 'module' => 'tax'],
        ['slug' => 'reports.view', 'name' => 'View Financial Statements', 'module' => 'reports'],
        ['slug' => 'audit_logs.view', 'name' => 'View Audit Logs', 'module' => 'audit'],
        ['slug' => 'employees.view', 'name' => 'View Employees & Contracts', 'module' => 'payroll'],
        ['slug' => 'employees.manage', 'name' => 'Manage Employees & Contracts', 'module' => 'payroll'],
        ['slug' => 'attendance.view', 'name' => 'View Attendance & Timesheets', 'module' => 'payroll'],
        ['slug' => 'attendance.manage', 'name' => 'Log & Approve Attendance', 'module' => 'payroll'],
        ['slug' => 'payroll.view', 'name' => 'View Payroll Runs & Settlements', 'module' => 'payroll'],
        ['slug' => 'payroll.manage', 'name' => 'Generate Draft Payroll & Settlements', 'module' => 'payroll'],
        ['slug' => 'payroll.approve', 'name' => 'Approve Payroll & Post Accounting', 'module' => 'payroll'],
        ['slug' => 'payroll.pay', 'name' => 'Disburse Salary & Statutory Deposits', 'module' => 'payroll'],
        ['slug' => 'reimbursements.view', 'name' => 'View Expense Reimbursements & Personal Payments', 'module' => 'reimbursements'],
        ['slug' => 'reimbursements.create', 'name' => 'Create Expense Claims & Personal Payments', 'module' => 'reimbursements'],
        ['slug' => 'reimbursements.approve', 'name' => 'Approve & Post Reimbursements / Director Payments', 'module' => 'reimbursements'],
        ['slug' => 'reimbursements.pay', 'name' => 'Settle Reimbursements & Due to Director', 'module' => 'reimbursements'],
        ['slug' => 'reconciliation.view', 'name' => 'View Bank Statements & Reconciliations', 'module' => 'treasury'],
        ['slug' => 'reconciliation.manage', 'name' => 'Import & Reconcile Bank Statements', 'module' => 'treasury'],
        ['slug' => 'assets.view', 'name' => 'View Fixed Assets & Depreciation Schedules', 'module' => 'assets'],
        ['slug' => 'assets.manage', 'name' => 'Manage Fixed Assets & Post Depreciation', 'module' => 'assets'],
        ['slug' => 'bills.view_archive', 'name' => 'View All Sales & Purchase Bills Archive', 'module' => 'bills'],
        ['slug' => 'bills.share', 'name' => 'Upload Standalone Bills & Share Bills with Clients', 'module' => 'bills'],
    ];

    private const SALES_OPS = [
        'settings.view', 'fiscal_years.view', 'taxes.view', 'clients.view', 'clients.manage', 'vendors.view', 'vendors.manage',
        'items.view', 'items.manage', 'sales.view', 'sales.create', 'purchases.view', 'purchases.create', 'payments.view',
        'employees.view', 'attendance.view', 'attendance.manage', 'reimbursements.view', 'reimbursements.create',
        'reconciliation.view', 'assets.view',
    ];

    public function __construct(private readonly CompanyContext $context) {}

    /**
     * Gives the roles to the selected company, or to every company when none is selected.
     */
    public function run(): void
    {
        $permissions = $this->permissions();
        $selected = $this->context->current();

        foreach ($selected ? [$selected] : Company::query()->orderBy('id')->get() as $company) {
            $this->context->run($company, fn () => $this->roles($permissions));
        }
    }

    /**
     * @return array<string, int> ids by slug
     */
    private function permissions(): array
    {
        $existing = Permission::query()->get()->keyBy('slug');
        $ids = [];

        foreach (self::PERMISSIONS as $permission) {
            $model = $existing->get($permission['slug']) ?? Permission::firstOrCreate(['slug' => $permission['slug']], $permission);
            $model->update($permission);
            $ids[$permission['slug']] = $model->id;
        }

        return $ids;
    }

    /**
     * @param  array<string, int>  $permissions
     */
    private function roles(array $permissions): void
    {
        $this->role($permissions, 'admin', 'Administrator', 'Full system access', fn (string $slug): bool => true);
        $this->role($permissions, 'accountant', 'Accountant', 'Full accounting, tax, sales, purchase and reporting access', fn (string $slug): bool => $slug !== 'users.manage');
        $this->role($permissions, 'sales_ops', 'Sales & Operations', 'Manage clients, vendors, items and draft sales/purchases', fn (string $slug): bool => in_array($slug, self::SALES_OPS, true));
        $this->role($permissions, 'viewer', 'Auditor / Viewer', 'Read-only access across ledgers, VAT registers and statements', fn (string $slug): bool => str_ends_with($slug, '.view'));
    }

    /**
     * @param  array<string, int>  $permissions
     * @param  Closure(string): bool  $grants
     */
    private function role(array $permissions, string $slug, string $name, string $description, Closure $grants): void
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $name, 'description' => $description, 'is_system' => true]);
        $role->permissions()->syncWithoutDetaching(array_values(array_filter($permissions, $grants, ARRAY_FILTER_USE_KEY)));
    }
}
