<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $accounts = Account::with('parent:id,code,name')->orderBy('code')->get();

        return response()->json(['data' => $accounts]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', 'unique:accounts,code'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:asset,liability,equity,revenue,expense'],
            'sub_type' => ['nullable', 'string', 'max:40'],
            'normal_balance' => ['required', 'in:debit,credit'],
            'parent_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $account = Account::create([
            ...$validated,
            'is_system' => false,
            'is_control_account' => false,
        ]);
        $this->auditLogger->log('account.created', $account, null, $account->toArray());

        return response()->json(['data' => $account], 201);
    }

    public function update(Request $request, Account $account): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('accounts', 'code')->ignore($account->id)],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'sub_type' => ['nullable', 'string', 'max:40'],
            'parent_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $old = $account->toArray();
        $account->update($validated);
        $this->auditLogger->log('account.updated', $account, $old, $account->fresh()->toArray());

        return response()->json(['data' => $account->fresh()]);
    }
}
