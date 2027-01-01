<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CloudSetting;
use App\Models\Company;
use App\Models\PlanPayment;
use App\Services\CloudFiles;
use App\Services\CloudPlan;
use App\Support\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Where the administrators of a company on a cloud server pay for it.
 */
class BillingController extends Controller
{
    private const NEWEST_PAYMENTS = 50;

    public function __construct(
        private readonly CompanyContext $context,
        private readonly CloudPlan $cloudPlan,
        private readonly CloudFiles $files,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $company = $this->companyOfAdministrator($request);

        return response()->json(['data' => [
            'plan' => $this->cloudPlan->summary($company),
            'settings' => CloudSetting::current()->details(),
            'payments' => $company->planPayments()->latest('id')->limit(self::NEWEST_PAYMENTS)->get()
                ->map(fn (PlanPayment $payment): array => $payment->details()),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $company = $this->companyOfAdministrator($request);
        $validated = $request->validate([
            'period' => ['required', 'in:'.PlanPayment::PERIOD_MONTHLY.','.PlanPayment::PERIOD_YEARLY],
            'slip' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $payment = $this->cloudPlan->submitPayment($company, $request->user(), $validated['period'], $request->file('slip'));

        return response()->json(['data' => $payment->details()], 201);
    }

    public function slip(Request $request, string $payment): StreamedResponse
    {
        $slip = $this->companyOfAdministrator($request)->planPayments()->where('ulid', $payment)->firstOrFail();

        return $this->files->open($slip->slip_path);
    }

    public function qr(Request $request): StreamedResponse
    {
        $this->companyOfAdministrator($request);

        return $this->files->open(CloudSetting::current()->qr_path);
    }

    private function companyOfAdministrator(Request $request): Company
    {
        $company = $this->context->currentOrFail();

        abort_unless($request->user()->hasRole('admin'), 403, 'Only an administrator of the company can open Billing.');
        abort_if($this->cloudPlan->of($company) === null, 404, 'This company has no plan to pay for.');

        return $company;
    }
}
