<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\EmployeeTaxDeclaration;
use App\Models\EmploymentContract;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Services\AuditLogger;
use App\Support\BikramSambatCalendar;
use App\Support\CompanyContext;
use App\Support\Money;
use App\Support\RecordCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Employee::with([
            'contracts' => fn ($q) => $q->with('salaryExpenseAccount:id,code,name'),
            'taxDeclarations.fiscalYear:id,code,name',
            'attachments',
        ])->orderBy('employee_code');

        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(function ($q) use ($term) {
                $q->whereLike('full_name', "%{$term}%")
                    ->orWhereLike('employee_code', "%{$term}%")
                    ->orWhereLike('pan_number', "%{$term}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('employment_status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_code' => ['nullable', 'string', 'max:30', 'unique:employees,employee_code'],
            'user_id' => ['nullable', 'integer', $this->activeMember()],
            'full_name' => ['required', 'string', 'max:200'],
            'gender' => ['required', 'in:male,female,other'],
            'marital_status' => ['required', 'in:single,married'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'permanent_address' => ['nullable', 'string', 'max:255'],
            'temporary_address' => ['nullable', 'string', 'max:255'],
            'national_id_number' => ['nullable', 'string', 'max:60'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'is_pan_registered' => ['boolean'],
            'is_vat_registered' => ['boolean'],
            'ssf_number' => ['nullable', 'string', 'max:60'],
            'ssf_registration_status' => ['required', 'in:not_registered,enrolled_enova,enrolled_other_employer,exempt_pending_review'],
            'ssf_enrolled_other_employer' => ['boolean'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'bank_account_number' => ['nullable', 'string', 'max:80'],
            'bank_branch' => ['nullable', 'string', 'max:120'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:40'],
            'employment_status' => ['in:active,on_leave,completed,terminated'],
            'notes' => ['nullable', 'string'],
        ]);

        if (empty($validated['employee_code'])) {
            $validated['employee_code'] = RecordCode::next(Employee::class, 'employee_code', 'EMP-');
        }

        if (! array_key_exists('is_pan_registered', $validated)) {
            $validated['is_pan_registered'] = ! empty($validated['pan_number']);
        }

        $employee = Employee::create($validated);
        $this->auditLogger->log('employee.created', $employee, null, $employee->toArray());

        return response()->json(['data' => $employee->load(['contracts', 'taxDeclarations', 'attachments'])], 201);
    }

    public function show(Employee $employee): JsonResponse
    {
        return response()->json([
            'data' => $employee->load([
                'contracts.salaryExpenseAccount:id,code,name',
                'contracts.attachments',
                'taxDeclarations.fiscalYear:id,code,name',
                'attachments',
            ]),
        ]);
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $validated = $request->validate([
            'employee_code' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('employees', 'employee_code')->ignore($employee->id)],
            'user_id' => ['nullable', 'integer', $this->activeMember()],
            'full_name' => ['sometimes', 'required', 'string', 'max:200'],
            'gender' => ['sometimes', 'required', 'in:male,female,other'],
            'marital_status' => ['sometimes', 'required', 'in:single,married'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'permanent_address' => ['nullable', 'string', 'max:255'],
            'temporary_address' => ['nullable', 'string', 'max:255'],
            'national_id_number' => ['nullable', 'string', 'max:60'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'is_pan_registered' => ['boolean'],
            'is_vat_registered' => ['boolean'],
            'ssf_number' => ['nullable', 'string', 'max:60'],
            'ssf_registration_status' => ['sometimes', 'in:not_registered,enrolled_enova,enrolled_other_employer,exempt_pending_review'],
            'ssf_enrolled_other_employer' => ['boolean'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'bank_account_number' => ['nullable', 'string', 'max:80'],
            'bank_branch' => ['nullable', 'string', 'max:120'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:40'],
            'employment_status' => ['sometimes', 'in:active,on_leave,completed,terminated'],
            'notes' => ['nullable', 'string'],
        ]);

        $old = $employee->toArray();
        $employee->update($validated);
        $this->auditLogger->log('employee.updated', $employee, $old, $employee->fresh()->toArray());

        return response()->json(['data' => $employee->fresh(['contracts', 'taxDeclarations', 'attachments'])]);
    }

    public function contractsIndex(Request $request): JsonResponse
    {
        $query = EmploymentContract::with([
            'employee:id,employee_code,full_name,pan_number,is_pan_registered,ssf_registration_status,employment_status',
            'salaryExpenseAccount:id,code,name',
            'attachments',
        ])->orderByDesc('start_date');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeContract(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'employment_type' => ['required', 'in:full_time,part_time,time_based,contract_based,work_based'],
            'employment_basis' => ['required', 'in:monthly_salary,time_based,hourly,work_based'],
            'job_title' => ['required', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:100'],
            'responsibilities' => ['nullable', 'string'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'working_hours_per_week' => ['required', 'numeric', 'min:0.5', 'max:84'],
            'working_days_per_week' => ['required', 'integer', 'min:1', 'max:7'],
            'payment_frequency' => ['required', 'in:monthly,biweekly,milestone'],
            'monthly_gross_salary' => ['required', 'numeric', 'min:0'],
            'basic_salary' => ['nullable', 'numeric', 'min:0'],
            'allowance_amount' => ['nullable', 'numeric', 'min:0'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'total_contract_value' => ['nullable', 'numeric', 'min:0'],
            'apply_ssf' => ['boolean'],
            'apply_pf_gratuity' => ['boolean'],
            'festival_allowance_eligible' => ['boolean'],
            'employer_bears_tax' => ['boolean'],
            'salary_expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'terms_summary' => ['nullable', 'string'],
            'status' => ['in:draft,active,completed,terminated'],
        ]);

        $startBs = BikramSambatCalendar::adToBs($validated['start_date']);
        $endBs = ! empty($validated['end_date'])
            ? BikramSambatCalendar::adToBs($validated['end_date'])['formatted']
            : null;

        $monthlyGross = Money::round($validated['monthly_gross_salary'], 2);
        $basicSalary = array_key_exists('basic_salary', $validated) && $validated['basic_salary'] !== null
            ? Money::round($validated['basic_salary'], 2)
            : $monthlyGross;
        $allowanceAmount = array_key_exists('allowance_amount', $validated) && $validated['allowance_amount'] !== null
            ? Money::round($validated['allowance_amount'], 2)
            : Money::sub($monthlyGross, $basicSalary, 2);
        if (Money::lt($allowanceAmount, '0')) {
            $allowanceAmount = '0.00';
        }

        $salaryAccountId = $validated['salary_expense_account_id']
            ?? Account::where('code', '5100')->value('id');

        $contract = EmploymentContract::create([
            'contract_number' => RecordCode::next(EmploymentContract::class, 'contract_number', "EMPCON-{$startBs['year']}-"),
            'employee_id' => $validated['employee_id'],
            'employment_type' => $validated['employment_type'],
            'employment_basis' => $validated['employment_basis'],
            'job_title' => $validated['job_title'],
            'department' => $validated['department'] ?? null,
            'responsibilities' => $validated['responsibilities'] ?? null,
            'start_date' => $validated['start_date'],
            'start_bs_date' => $startBs['formatted'],
            'end_date' => $validated['end_date'] ?? null,
            'end_bs_date' => $endBs,
            'working_hours_per_week' => $validated['working_hours_per_week'],
            'working_days_per_week' => $validated['working_days_per_week'],
            'payment_frequency' => $validated['payment_frequency'],
            'monthly_gross_salary' => Money::normalize($monthlyGross, 4),
            'basic_salary' => Money::normalize($basicSalary, 4),
            'allowance_amount' => Money::normalize($allowanceAmount, 4),
            'hourly_rate' => Money::normalize($validated['hourly_rate'] ?? '0', 4),
            'total_contract_value' => isset($validated['total_contract_value'])
                ? Money::normalize($validated['total_contract_value'], 4)
                : null,
            'apply_ssf' => $validated['apply_ssf'] ?? false,
            'apply_pf_gratuity' => $validated['apply_pf_gratuity'] ?? false,
            'festival_allowance_eligible' => $validated['festival_allowance_eligible'] ?? true,
            'employer_bears_tax' => $validated['employer_bears_tax'] ?? false,
            'salary_expense_account_id' => $salaryAccountId,
            'terms_summary' => $validated['terms_summary'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
        ]);

        $this->auditLogger->log('employment_contract.created', $contract, null, [
            'contract_number' => $contract->contract_number,
            'employee_id' => $contract->employee_id,
            'employment_type' => $contract->employment_type,
        ]);

        return response()->json([
            'data' => $contract->load(['employee', 'salaryExpenseAccount:id,code,name']),
        ], 201);
    }

    public function updateContract(Request $request, EmploymentContract $employmentContract): JsonResponse
    {
        $validated = $request->validate([
            'employment_type' => ['sometimes', 'in:full_time,part_time,time_based,contract_based,work_based'],
            'employment_basis' => ['sometimes', 'in:monthly_salary,time_based,hourly,work_based'],
            'job_title' => ['sometimes', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:100'],
            'responsibilities' => ['nullable', 'string'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'working_hours_per_week' => ['sometimes', 'numeric', 'min:0.5', 'max:84'],
            'working_days_per_week' => ['sometimes', 'integer', 'min:1', 'max:7'],
            'payment_frequency' => ['sometimes', 'in:monthly,biweekly,milestone'],
            'monthly_gross_salary' => ['sometimes', 'numeric', 'min:0'],
            'basic_salary' => ['sometimes', 'numeric', 'min:0'],
            'allowance_amount' => ['sometimes', 'numeric', 'min:0'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'total_contract_value' => ['nullable', 'numeric', 'min:0'],
            'apply_ssf' => ['boolean'],
            'apply_pf_gratuity' => ['boolean'],
            'festival_allowance_eligible' => ['boolean'],
            'employer_bears_tax' => ['boolean'],
            'salary_expense_account_id' => ['sometimes', 'integer', 'exists:accounts,id'],
            'terms_summary' => ['nullable', 'string'],
            'status' => ['sometimes', 'in:draft,active,completed,terminated'],
        ]);

        if (array_key_exists('start_date', $validated)) {
            $validated['start_bs_date'] = BikramSambatCalendar::adToBs($validated['start_date'])['formatted'];
        }
        if (array_key_exists('end_date', $validated)) {
            $validated['end_bs_date'] = $validated['end_date']
                ? BikramSambatCalendar::adToBs($validated['end_date'])['formatted']
                : null;
        }

        foreach (['monthly_gross_salary', 'basic_salary', 'allowance_amount', 'hourly_rate', 'total_contract_value'] as $moneyField) {
            if (array_key_exists($moneyField, $validated) && $validated[$moneyField] !== null) {
                $validated[$moneyField] = Money::normalize($validated[$moneyField], 4);
            }
        }

        $old = $employmentContract->toArray();
        $employmentContract->update($validated);
        $this->auditLogger->log('employment_contract.updated', $employmentContract, $old, $employmentContract->fresh()->toArray());

        return response()->json([
            'data' => $employmentContract->fresh(['employee', 'salaryExpenseAccount:id,code,name']),
        ]);
    }

    public function destroyContract(EmploymentContract $employmentContract): JsonResponse
    {
        if ($employmentContract->payrollItems()->exists() || $employmentContract->attendanceLogs()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a contract that already has attendance logs or payroll items. Mark it terminated/completed instead.',
            ], 422);
        }

        $old = $employmentContract->toArray();
        $employmentContract->delete();
        $this->auditLogger->log('employment_contract.deleted', null, $old, null);

        return response()->json([], 204);
    }

    public function contractDocument(EmploymentContract $employmentContract): JsonResponse
    {
        $employmentContract->load(['employee', 'salaryExpenseAccount:id,code,name']);
        $company = CompanySetting::with('activeFiscalYear')->first();

        return response()->json([
            'data' => [
                'company' => $company,
                'contract' => $employmentContract,
                'employee' => $employmentContract->employee,
                'legal_notices' => [
                    'Employee PAN registration does NOT classify this engagement as a freelance/service contract.',
                    'Salary tax is computed using annualized Nepal Income Tax slabs for the active Fiscal Year (declared other-employer income included).',
                    ($company?->company_name ?? 'The employer').' assigns work schedule, instructions, and supervision.',
                ],
            ],
        ]);
    }

    public function storeTaxDeclaration(Request $request, Employee $employee): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'other_employer_annual_income_npr' => ['required', 'numeric', 'min:0'],
            'other_employer_tax_deducted_npr' => ['required', 'numeric', 'min:0'],
            'approved_retirement_deduction_npr' => ['numeric', 'min:0'],
            'life_insurance_deduction_npr' => ['numeric', 'min:0'],
            'claim_female_rebate' => ['boolean'],
            'declaration_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $declaration = EmployeeTaxDeclaration::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'fiscal_year_id' => $validated['fiscal_year_id'],
            ],
            [
                'other_employer_annual_income_npr' => Money::normalize($validated['other_employer_annual_income_npr'], 4),
                'other_employer_tax_deducted_npr' => Money::normalize($validated['other_employer_tax_deducted_npr'], 4),
                'approved_retirement_deduction_npr' => Money::normalize($validated['approved_retirement_deduction_npr'] ?? '0', 4),
                'life_insurance_deduction_npr' => Money::normalize($validated['life_insurance_deduction_npr'] ?? '0', 4),
                'claim_female_rebate' => $validated['claim_female_rebate'] ?? false,
                'declaration_date' => $validated['declaration_date'],
                'notes' => $validated['notes'] ?? null,
            ],
        );

        $this->auditLogger->log('employee_tax_declaration.saved', $declaration, null, $declaration->toArray());

        return response()->json(['data' => $declaration->load('fiscalYear:id,code,name')], 201);
    }

    public function slabsIndex(Request $request): JsonResponse
    {
        $query = PayrollTaxSlab::with('fiscalYear:id,code,name')->orderBy('fiscal_year_id')->orderBy('slab_order');
        if ($request->filled('fiscal_year_id')) {
            $query->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeSlab(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'slab_order' => ['required', 'integer', 'min:1', 'max:20'],
            'slab_name' => ['required', 'string', 'max:120'],
            'min_amount' => ['required', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'gt:min_amount'],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_sst_slab' => ['boolean'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'is_active' => ['boolean'],
        ]);

        $slab = PayrollTaxSlab::updateOrCreate(
            [
                'fiscal_year_id' => $validated['fiscal_year_id'],
                'slab_order' => $validated['slab_order'],
            ],
            [
                'slab_name' => $validated['slab_name'],
                'min_amount' => Money::normalize($validated['min_amount'], 4),
                'max_amount' => isset($validated['max_amount']) ? Money::normalize($validated['max_amount'], 4) : null,
                'rate_percent' => Money::normalize($validated['rate_percent'], 4),
                'is_sst_slab' => $validated['is_sst_slab'] ?? false,
                'effective_from' => $validated['effective_from'],
                'effective_to' => $validated['effective_to'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ],
        );

        $this->auditLogger->log('payroll_tax_slab.saved', $slab, null, $slab->toArray());

        return response()->json(['data' => $slab->load('fiscalYear:id,code,name')], 201);
    }

    public function updateSlab(Request $request, PayrollTaxSlab $payrollTaxSlab): JsonResponse
    {
        $validated = $request->validate([
            'slab_name' => ['sometimes', 'string', 'max:120'],
            'min_amount' => ['sometimes', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric'],
            'rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'is_sst_slab' => ['boolean'],
            'is_active' => ['boolean'],
        ]);

        $old = $payrollTaxSlab->toArray();
        $payrollTaxSlab->update($validated);
        $this->auditLogger->log('payroll_tax_slab.updated', $payrollTaxSlab, $old, $payrollTaxSlab->fresh()->toArray());

        return response()->json(['data' => $payrollTaxSlab->fresh('fiscalYear:id,code,name')]);
    }

    public function statutoryConfigsIndex(Request $request): JsonResponse
    {
        $query = PayrollStatutoryConfig::with('fiscalYear:id,code,name')->orderByDesc('fiscal_year_id');
        if ($request->filled('fiscal_year_id')) {
            $query->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function updateStatutoryConfig(Request $request, PayrollStatutoryConfig $payrollStatutoryConfig): JsonResponse
    {
        $validated = $request->validate([
            'ssf_employee_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'ssf_employer_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'pf_employee_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'pf_employer_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'gratuity_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'festival_allowance_months' => ['sometimes', 'numeric', 'min:0', 'max:12'],
            'overtime_multiplier' => ['sometimes', 'numeric', 'min:1', 'max:5'],
            'female_tax_rebate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'part_time_hours_threshold_weekly' => ['sometimes', 'numeric', 'min:1', 'max:48'],
            'min_monthly_basic_npr' => ['sometimes', 'numeric', 'min:0'],
            'min_monthly_allowance_npr' => ['sometimes', 'numeric', 'min:0'],
            'min_hourly_part_time_npr' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $old = $payrollStatutoryConfig->toArray();
        $payrollStatutoryConfig->update($validated);
        $this->auditLogger->log('payroll_statutory_config.updated', $payrollStatutoryConfig, $old, $payrollStatutoryConfig->fresh()->toArray());

        return response()->json(['data' => $payrollStatutoryConfig->fresh('fiscalYear:id,code,name')]);
    }

    /**
     * Memberships of all companies share one table, so the rule has to name the company.
     */
    private function activeMember(): Exists
    {
        return Rule::exists('company_user', 'user_id')
            ->where('company_id', $this->context->id())
            ->where('is_active', true);
    }
}
