<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PlanPayment;
use App\Services\CloudFiles;
use App\Services\CloudPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The deposit slips of all companies, for the operator who checks them against the bank account.
 */
class OperatorPaymentController extends Controller
{
    public function __construct(
        private readonly CloudPlan $cloudPlan,
        private readonly CloudFiles $files,
    ) {}

    public function index(): JsonResponse
    {
        $payments = PlanPayment::query()
            ->with('company')
            ->orderByRaw('status = ? desc', [PlanPayment::STATUS_WAITING])
            ->latest('id')
            ->paginate(25);

        return response()->json($payments->through(fn (PlanPayment $payment): array => [
            ...$payment->details(),
            'company_name' => $payment->company->name,
        ]));
    }

    public function slip(PlanPayment $planPayment): StreamedResponse
    {
        return $this->files->open($planPayment->slip_path);
    }

    public function approve(PlanPayment $planPayment): JsonResponse
    {
        return response()->json(['email_sent' => $this->cloudPlan->approvePayment($planPayment)]);
    }

    public function refuse(Request $request, PlanPayment $planPayment): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return response()->json(['email_sent' => $this->cloudPlan->refusePayment($planPayment, $validated['reason'])]);
    }
}
