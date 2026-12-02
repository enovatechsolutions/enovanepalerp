<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankAccountController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $banks = BankAccount::with('coaAccount:id,code,name')->orderBy('account_name')->get();

        return response()->json(['data' => $banks]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_name' => ['required', 'string', 'max:150'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'max:80'],
            'branch' => ['nullable', 'string', 'max:100'],
            'swift_code' => ['nullable', 'string', 'max:30'],
            'currency_code' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            'coa_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'is_cash' => ['boolean'],
            'opening_balance' => ['numeric', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $bank = BankAccount::create($validated);
        $this->auditLogger->log('bank_account.created', $bank, null, $bank->toArray());

        return response()->json(['data' => $bank->load('coaAccount:id,code,name')], 201);
    }

    public function update(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $validated = $request->validate([
            'account_name' => ['sometimes', 'required', 'string', 'max:150'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'max:80'],
            'branch' => ['nullable', 'string', 'max:100'],
            'swift_code' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);

        $old = $bankAccount->toArray();
        $bankAccount->update($validated);
        $this->auditLogger->log('bank_account.updated', $bankAccount, $old, $bankAccount->fresh()->toArray());

        return response()->json(['data' => $bankAccount->fresh('coaAccount:id,code,name')]);
    }
}
