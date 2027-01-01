<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyPlan;
use App\Models\CompanySetting;
use App\Models\User;
use App\Services\CloudPlan;
use App\Services\MembershipService;
use App\Support\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The companies of a cloud server as its operator sees them: who they are and until when they may
 * work, and nothing from their books.
 */
class OperatorCompanyController extends Controller
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly CloudPlan $cloudPlan,
        private readonly MembershipService $memberships,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:200']]);

        $plans = CompanyPlan::query()
            ->with('company')
            ->when($validated['search'] ?? null, fn (Builder $query, string $name) => $query
                ->whereHas('company', fn (Builder $query) => $query->whereLike('name', "%{$name}%")))
            ->orderByRaw('status = ? desc', [CompanyPlan::STATUS_WAITING])
            ->orderByRaw('ends_on is null')
            ->orderBy('ends_on')
            ->orderBy('id')
            ->paginate(25);

        return response()->json($plans->through($this->describe(...)));
    }

    public function approve(Company $company): JsonResponse
    {
        return $this->answer($this->cloudPlan->approve($company));
    }

    public function refuse(Request $request, Company $company): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->answer($this->cloudPlan->refuse($company, $validated['reason']));
    }

    public function changeEndDate(Request $request, Company $company): JsonResponse
    {
        $validated = $request->validate(['ends_on' => ['present', 'nullable', 'date_format:Y-m-d', 'before:2100-01-01']]);

        $this->cloudPlan->changeEndDate($company, $validated['ends_on'] === null ? null : CarbonImmutable::parse($validated['ends_on']));

        return response()->json(status: 204);
    }

    private function answer(bool $emailSent): JsonResponse
    {
        return response()->json(['email_sent' => $emailSent]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(CompanyPlan $plan): array
    {
        $company = $plan->company;
        $settings = $this->context->run($company, fn (): ?CompanySetting => CompanySetting::current());

        return [
            'id' => $company->ulid,
            'name' => $company->name,
            'pan_number' => $settings?->pan_number,
            'city' => $settings?->city,
            'administrators' => $this->memberships->holdersOfTheAdminRole($company)->map(fn (User $person): array => $person->only(['name', 'email'])),
            'state' => $plan->state(),
            'ends_on' => $plan->ends_on?->toDateString(),
            'refusal_reason' => $plan->refusal_reason,
            'created_at' => $plan->created_at->toIso8601String(),
        ];
    }
}
