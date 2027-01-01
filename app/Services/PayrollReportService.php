<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Models\FinalSettlement;
use App\Models\FiscalYear;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryDeposit;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class PayrollReportService
{
    /**
     * Report 1: Employee-wise payroll history across approved/paid runs.
     *
     * @return array<string, mixed>
     */
    public function employeePayrollHistory(?int $employeeId = null, ?int $fiscalYearId = null): array
    {
        $query = PayrollItem::with([
            'employee:id,employee_code,full_name,pan_number,ssf_registration_status',
            'contract:id,contract_number,employment_type,job_title',
            'payrollRun:id,payroll_number,fiscal_year_id,bs_period,run_date,bs_date,status',
            'payments:id,payroll_item_id,payment_number,payment_date,bs_date,amount_npr,payment_method,reference_no',
        ])->whereHas('payrollRun', function ($q) use ($fiscalYearId) {
            $q->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ]);
            if ($fiscalYearId) {
                $q->where('fiscal_year_id', $fiscalYearId);
            }
        })->orderByDesc('id');

        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }

        $items = $query->get();

        return [
            'rows' => $items,
            'totals' => [
                'gross_salary_npr' => Money::sum($items->pluck('gross_salary_npr')->all(), 2),
                'income_tax_tds_npr' => Money::sum($items->pluck('income_tax_tds_npr')->all(), 2),
                'employee_ssf_npr' => Money::sum($items->pluck('employee_ssf_npr')->all(), 2),
                'employer_ssf_npr' => Money::sum($items->pluck('employer_ssf_npr')->all(), 2),
                'net_salary_payable_npr' => Money::sum($items->pluck('net_salary_payable_npr')->all(), 2),
                'paid_amount_npr' => Money::sum($items->pluck('paid_amount_npr')->all(), 2),
                'outstanding_amount_npr' => Money::sum($items->pluck('outstanding_amount_npr')->all(), 2),
            ],
        ];
    }

    /**
     * Report 2: Monthly salary expenses by BS period.
     *
     * @return array<string, mixed>
     */
    public function monthlySalaryExpenses(?int $fiscalYearId = null): array
    {
        $query = PayrollRun::withCount('items')
            ->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ])
            ->orderByDesc('bs_period');

        if ($fiscalYearId) {
            $query->where('fiscal_year_id', $fiscalYearId);
        }

        $runs = $query->get();

        return [
            'rows' => $runs->map(function (PayrollRun $run) {
                $employerContributions = Money::add($run->total_employer_ssf_npr, $run->total_employer_pf_gratuity_npr, 2);

                return [
                    'payroll_run_id' => $run->id,
                    'payroll_number' => $run->payroll_number,
                    'bs_period' => $run->bs_period,
                    'run_date' => $run->run_date?->toDateString(),
                    'status' => $run->status,
                    'employee_count' => $run->items_count,
                    'gross_salary_npr' => Money::round($run->total_gross_npr, 2),
                    'employer_contributions_npr' => $employerContributions,
                    'total_employer_cost_npr' => Money::add($run->total_gross_npr, $employerContributions, 2),
                    'tax_deducted_npr' => Money::round($run->total_tax_deducted_npr, 2),
                    'net_payable_npr' => Money::round($run->total_net_payable_npr, 2),
                    'paid_npr' => Money::round($run->total_paid_npr, 2),
                ];
            })->values(),
            'totals' => [
                'gross_salary_npr' => Money::sum($runs->pluck('total_gross_npr')->all(), 2),
                'tax_deducted_npr' => Money::sum($runs->pluck('total_tax_deducted_npr')->all(), 2),
                'net_payable_npr' => Money::sum($runs->pluck('total_net_payable_npr')->all(), 2),
                'paid_npr' => Money::sum($runs->pluck('total_paid_npr')->all(), 2),
            ],
        ];
    }

    /**
     * Report 3: Attendance and working hours with weekly, monthly, and cumulative contract totals.
     *
     * @return array<string, mixed>
     */
    public function attendanceAndWorkingHours(?int $employeeId = null, ?string $bsPeriod = null, ?int $contractId = null): array
    {
        $query = AttendanceLog::with([
            'employee:id,employee_code,full_name',
            'contract:id,contract_number,working_hours_per_week,working_days_per_week',
            'approver:id,name',
        ])->orderBy('work_date');

        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }
        if ($bsPeriod) {
            $query->where('bs_period', $bsPeriod);
        }
        if ($contractId) {
            $query->where('employment_contract_id', $contractId);
        }

        $logs = $query->get();

        $weeklyTotals = $logs->groupBy(fn (AttendanceLog $log) => $log->employee_id.'|'.CarbonImmutable::parse($log->work_date)->startOfWeek()->toDateString())
            ->map(function (Collection $group) {
                $first = $group->first();
                $totalHours = Money::sum($group->pluck('hours_worked')->all(), 2);
                $scheduled = $first->contract ? (string) $first->contract->working_hours_per_week : '0.00';

                return [
                    'employee_id' => $first->employee_id,
                    'employee_name' => $first->employee?->full_name,
                    'week_start' => CarbonImmutable::parse($first->work_date)->startOfWeek()->toDateString(),
                    'days_logged' => $group->where('status', 'present')->count(),
                    'regular_hours' => $totalHours,
                    'overtime_hours' => Money::sum($group->pluck('overtime_hours')->all(), 2),
                    'scheduled_weekly_hours' => Money::round($scheduled, 2),
                    'exceeds_scheduled_weekly' => Money::gt($scheduled, '0') && Money::gt($totalHours, $scheduled),
                ];
            })->values();

        $monthlyTotals = $logs->groupBy(fn (AttendanceLog $log) => $log->employee_id.'|'.$log->bs_period)
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'employee_id' => $first->employee_id,
                    'employee_name' => $first->employee?->full_name,
                    'bs_period' => $first->bs_period,
                    'days_present' => $group->where('status', 'present')->count(),
                    'approved_leave_days' => $group->whereIn('status', ['leave_annual', 'leave_sick'])->count(),
                    'unpaid_or_absent_days' => $group->whereIn('status', ['leave_unpaid', 'absent'])->count(),
                    'regular_hours' => Money::sum($group->pluck('hours_worked')->all(), 2),
                    'overtime_hours' => Money::sum($group->pluck('overtime_hours')->all(), 2),
                    'approved_regular_hours' => Money::sum($group->where('approval_status', 'approved')->pluck('hours_worked')->all(), 2),
                ];
            })->values();

        $contractTotals = $logs->groupBy('employment_contract_id')
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'employment_contract_id' => $first->employment_contract_id,
                    'contract_number' => $first->contract?->contract_number,
                    'employee_id' => $first->employee_id,
                    'employee_name' => $first->employee?->full_name,
                    'total_days_present' => $group->where('status', 'present')->count(),
                    'cumulative_regular_hours' => Money::sum($group->pluck('hours_worked')->all(), 2),
                    'cumulative_overtime_hours' => Money::sum($group->pluck('overtime_hours')->all(), 2),
                ];
            })->values();

        return [
            'daily_logs' => $logs,
            'weekly_totals' => $weeklyTotals,
            'monthly_totals' => $monthlyTotals,
            'contract_totals' => $contractTotals,
        ];
    }

    /**
     * Report 4: Salary income tax / SST deductions and e-TDS deposit reconciliation.
     *
     * @return array<string, mixed>
     */
    public function taxDeductionsAndDeposits(?int $fiscalYearId = null): array
    {
        $itemsQuery = PayrollItem::with([
            'employee:id,employee_code,full_name,pan_number,is_pan_registered',
            'payrollRun:id,payroll_number,fiscal_year_id,bs_period,run_date,status',
        ])->whereHas('payrollRun', function ($q) use ($fiscalYearId) {
            $q->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ]);
            if ($fiscalYearId) {
                $q->where('fiscal_year_id', $fiscalYearId);
            }
        });

        $items = $itemsQuery->get();

        $settlementsQuery = FinalSettlement::with('employee:id,employee_code,full_name,pan_number,is_pan_registered')
            ->where('benefits_tax_npr', '>', 0);
        if ($fiscalYearId) {
            $fiscalYear = FiscalYear::findOrFail($fiscalYearId);
            $settlementsQuery->whereBetween('settlement_date', [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString()]);
        }
        $settlements = $settlementsQuery->get();

        $depositsQuery = PayrollStatutoryDeposit::with('bankAccount:id,bank_name,account_name')
            ->where('deposit_type', 'income_tax_tds')
            ->orderByDesc('deposit_date');
        if ($fiscalYearId) {
            $depositsQuery->where('fiscal_year_id', $fiscalYearId);
        }
        $deposits = $depositsQuery->get();

        $totalDeducted = Money::sum([...$items->pluck('income_tax_tds_npr'), ...$settlements->pluck('benefits_tax_npr')], 2);
        $totalDeposited = Money::sum($deposits->pluck('amount_npr')->all(), 2);
        $pendingRemittance = Money::sub($totalDeducted, $totalDeposited, 2);

        return [
            'deductions' => $items,
            'settlement_deductions' => $settlements,
            'deposits' => $deposits,
            'summary' => [
                'total_tax_deducted_npr' => $totalDeducted,
                'total_tax_deposited_npr' => $totalDeposited,
                'pending_etds_remittance_npr' => Money::lt($pendingRemittance, '0') ? '0.00' : $pendingRemittance,
            ],
        ];
    }

    /**
     * Report 5: SSF & PF/Gratuity contributions and deposits.
     *
     * @return array<string, mixed>
     */
    public function ssfContributions(?int $fiscalYearId = null): array
    {
        $itemsQuery = PayrollItem::with([
            'employee:id,employee_code,full_name,ssf_number,ssf_registration_status,ssf_enrolled_other_employer',
            'payrollRun:id,payroll_number,fiscal_year_id,bs_period,status',
        ])->whereHas('payrollRun', function ($q) use ($fiscalYearId) {
            $q->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ]);
            if ($fiscalYearId) {
                $q->where('fiscal_year_id', $fiscalYearId);
            }
        });

        $items = $itemsQuery->get();

        $depositsQuery = PayrollStatutoryDeposit::with('bankAccount:id,bank_name,account_name')
            ->whereIn('deposit_type', ['ssf', 'pf_gratuity'])
            ->orderByDesc('deposit_date');
        if ($fiscalYearId) {
            $depositsQuery->where('fiscal_year_id', $fiscalYearId);
        }
        $deposits = $depositsQuery->get();

        $employeeSsf = Money::sum($items->pluck('employee_ssf_npr')->all(), 2);
        $employerSsf = Money::sum($items->pluck('employer_ssf_npr')->all(), 2);

        return [
            'items' => $items,
            'deposits' => $deposits,
            'summary' => [
                'employee_ssf_total_npr' => $employeeSsf,
                'employer_ssf_total_npr' => $employerSsf,
                'combined_ssf_total_npr' => Money::add($employeeSsf, $employerSsf, 2),
                'employee_pf_total_npr' => Money::sum($items->pluck('employee_pf_npr')->all(), 2),
                'employer_pf_gratuity_total_npr' => Money::sum($items->pluck('employer_pf_gratuity_npr')->all(), 2),
                'total_deposited_npr' => Money::sum($deposits->pluck('amount_npr')->all(), 2),
            ],
        ];
    }

    /**
     * Report 6: Festival allowance and statutory benefits accrued/settled.
     *
     * @return array<string, mixed>
     */
    public function festivalAllowanceAndBenefits(?int $fiscalYearId = null): array
    {
        $payrollBenefits = PayrollItem::with([
            'employee:id,employee_code,full_name',
            'payrollRun:id,payroll_number,fiscal_year_id,bs_period,status',
        ])->where('festival_allowance_npr', '>', 0)
            ->whereHas('payrollRun', function ($q) use ($fiscalYearId) {
                $q->whereIn('status', [
                    PayrollRun::STATUS_APPROVED,
                    PayrollRun::STATUS_PARTIALLY_PAID,
                    PayrollRun::STATUS_PAID,
                ]);
                if ($fiscalYearId) {
                    $q->where('fiscal_year_id', $fiscalYearId);
                }
            })->get();

        $settlements = FinalSettlement::with([
            'employee:id,employee_code,full_name',
            'contract:id,contract_number,start_date,end_date',
        ])->orderByDesc('settlement_date')->get();

        return [
            'monthly_festival_allowances' => $payrollBenefits,
            'final_settlement_benefits' => $settlements,
            'totals' => [
                'payroll_festival_allowance_npr' => Money::sum($payrollBenefits->pluck('festival_allowance_npr')->all(), 2),
                'settlement_festival_allowance_npr' => Money::sum($settlements->pluck('festival_allowance_due_npr')->all(), 2),
                'settlement_leave_encashment_npr' => Money::sum($settlements->pluck('leave_encashment_npr')->all(), 2),
                'settlement_other_dues_npr' => Money::sum($settlements->pluck('other_statutory_dues_npr')->all(), 2),
            ],
        ];
    }

    /**
     * Report 7: Outstanding unpaid/partially paid salaries.
     *
     * @return array<string, mixed>
     */
    public function outstandingSalaryPayments(): array
    {
        $items = PayrollItem::with([
            'employee:id,employee_code,full_name,bank_name,bank_account_number',
            'payrollRun:id,payroll_number,bs_period,run_date,status',
        ])->where('outstanding_amount_npr', '>', 0)
            ->whereHas('payrollRun', function ($q) {
                $q->whereIn('status', [
                    PayrollRun::STATUS_APPROVED,
                    PayrollRun::STATUS_PARTIALLY_PAID,
                ]);
            })
            ->orderByDesc('id')
            ->get();

        return [
            'rows' => $items,
            'total_outstanding_npr' => Money::sum($items->pluck('outstanding_amount_npr')->all(), 2),
        ];
    }

    /**
     * Report 8: Contract expiry & employee compliance status.
     *
     * @return array<string, mixed>
     */
    public function contractExpiryAndStatus(int $withinDays = 45): array
    {
        $today = CarbonImmutable::today();
        $cutoff = $today->addDays($withinDays);

        $contracts = EmploymentContract::with('employee:id,employee_code,full_name,pan_number,is_pan_registered,ssf_registration_status,employment_status')
            ->orderBy('end_date')
            ->get()
            ->map(function (EmploymentContract $contract) use ($today, $cutoff) {
                $daysRemaining = $contract->end_date ? $today->diffInDays(CarbonImmutable::parse($contract->end_date), false) : null;
                $expiryFlag = 'open_ended';
                if ($contract->status === 'completed') {
                    $expiryFlag = 'completed';
                } elseif ($contract->end_date) {
                    if ($daysRemaining < 0) {
                        $expiryFlag = 'expired';
                    } elseif (CarbonImmutable::parse($contract->end_date)->lte($cutoff)) {
                        $expiryFlag = 'expiring_soon';
                    } else {
                        $expiryFlag = 'active';
                    }
                }

                return [
                    'contract_id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'employee_id' => $contract->employee_id,
                    'employee_code' => $contract->employee?->employee_code,
                    'employee_name' => $contract->employee?->full_name,
                    'employment_type' => $contract->employment_type,
                    'employment_basis' => $contract->employment_basis,
                    'job_title' => $contract->job_title,
                    'start_date' => $contract->start_date?->toDateString(),
                    'start_bs_date' => $contract->start_bs_date,
                    'end_date' => $contract->end_date?->toDateString(),
                    'end_bs_date' => $contract->end_bs_date,
                    'days_remaining' => $daysRemaining,
                    'expiry_flag' => $expiryFlag,
                    'contract_status' => $contract->status,
                    'employee_status' => $contract->employee?->employment_status,
                    'ssf_status' => $contract->employee?->ssf_registration_status,
                    'pan_registered' => (bool) $contract->employee?->is_pan_registered,
                ];
            });

        $employees = Employee::select('id', 'employee_code', 'full_name', 'employment_status', 'is_pan_registered', 'ssf_registration_status')
            ->orderBy('employee_code')
            ->get();

        return [
            'contracts' => $contracts,
            'employees' => $employees,
        ];
    }
}
