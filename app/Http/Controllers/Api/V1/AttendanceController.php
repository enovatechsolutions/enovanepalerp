<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\EmploymentContract;
use App\Services\AuditLogger;
use App\Services\PayrollReportService;
use App\Support\BikramSambatCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly PayrollReportService $reportService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $report = $this->reportService->attendanceAndWorkingHours(
            employeeId: $request->filled('employee_id') ? $request->integer('employee_id') : null,
            bsPeriod: $request->filled('bs_period') ? $request->string('bs_period')->toString() : null,
            contractId: $request->filled('employment_contract_id') ? $request->integer('employment_contract_id') : null,
        );

        return response()->json(['data' => $report]);
    }

    public function store(Request $request): JsonResponse
    {
        $entriesPayload = $request->has('entries')
            ? $request->validate([
                'entries' => ['required', 'array', 'min:1'],
                'entries.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
                'entries.*.employment_contract_id' => ['required', 'integer', 'exists:employment_contracts,id'],
                'entries.*.work_date' => ['required', 'date'],
                'entries.*.hours_worked' => ['required', 'numeric', 'min:0', 'max:24'],
                'entries.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:16'],
                'entries.*.status' => ['required', 'in:present,leave_annual,leave_sick,leave_unpaid,absent,holiday'],
                'entries.*.task_notes' => ['nullable', 'string', 'max:400'],
            ])['entries']
            : [
                $request->validate([
                    'employee_id' => ['required', 'integer', 'exists:employees,id'],
                    'employment_contract_id' => ['required', 'integer', 'exists:employment_contracts,id'],
                    'work_date' => ['required', 'date'],
                    'hours_worked' => ['required', 'numeric', 'min:0', 'max:24'],
                    'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:16'],
                    'status' => ['required', 'in:present,leave_annual,leave_sick,leave_unpaid,absent,holiday'],
                    'task_notes' => ['nullable', 'string', 'max:400'],
                ]),
            ];

        $saved = DB::transaction(function () use ($entriesPayload) {
            $results = [];
            foreach ($entriesPayload as $entry) {
                $contract = EmploymentContract::findOrFail($entry['employment_contract_id']);
                if ((int) $contract->employee_id !== (int) $entry['employee_id']) {
                    throw new InvalidArgumentException('Employment contract does not belong to the specified employee.');
                }

                $bs = BikramSambatCalendar::adToBs($entry['work_date']);

                $log = AttendanceLog::updateOrCreate(
                    [
                        'employee_id' => $entry['employee_id'],
                        'work_date' => $entry['work_date'],
                    ],
                    [
                        'employment_contract_id' => $contract->id,
                        'bs_date' => $bs['formatted'],
                        'bs_period' => $bs['vat_period'],
                        'hours_worked' => $entry['hours_worked'],
                        'overtime_hours' => $entry['overtime_hours'] ?? 0,
                        'status' => $entry['status'],
                        'task_notes' => $entry['task_notes'] ?? null,
                        'approval_status' => 'pending',
                        'approved_by' => null,
                        'approved_at' => null,
                    ],
                );

                $this->auditLogger->log('attendance.logged', $log, null, [
                    'work_date' => $log->work_date->toDateString(),
                    'hours_worked' => $log->hours_worked,
                    'status' => $log->status,
                ]);

                $results[] = $log->load(['employee:id,employee_code,full_name', 'contract:id,contract_number']);
            }

            return $results;
        });

        return response()->json(['data' => count($saved) === 1 ? $saved[0] : $saved], 201);
    }

    public function approve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'attendance_log_ids' => ['required', 'array', 'min:1'],
            'attendance_log_ids.*' => ['required', 'integer', 'exists:attendance_logs,id'],
            'decision' => ['required', 'in:approved,rejected'],
        ]);

        $logs = AttendanceLog::whereIn('id', $validated['attendance_log_ids'])->get();
        foreach ($logs as $log) {
            $oldStatus = $log->approval_status;
            $log->update([
                'approval_status' => $validated['decision'],
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);
            $this->auditLogger->log('attendance.'.$validated['decision'], $log, ['approval_status' => $oldStatus], ['approval_status' => $validated['decision']]);
        }

        return response()->json(['data' => $logs->fresh(['employee:id,employee_code,full_name', 'approver:id,name'])]);
    }
}
