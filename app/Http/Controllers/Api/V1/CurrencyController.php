<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $currencies = Currency::orderByDesc('is_base')->orderBy('code')->get();
        $rates = ExchangeRate::orderByDesc('effective_date')->orderByDesc('id')->limit(50)->get();

        return response()->json([
            'currencies' => $currencies,
            'exchange_rates' => $rates,
        ]);
    }

    public function storeExchangeRate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_currency' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            'to_currency' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'effective_date' => ['required', 'date'],
            'source' => ['nullable', 'string', 'max:60'],
        ]);

        $rate = ExchangeRate::updateOrCreate(
            [
                'from_currency' => strtoupper($validated['from_currency']),
                'to_currency' => strtoupper($validated['to_currency']),
                'effective_date' => $validated['effective_date'],
            ],
            [
                'rate' => $validated['rate'],
                'source' => $validated['source'] ?? 'Manual',
                'created_by' => $request->user()->id,
            ]
        );

        $this->auditLogger->log('exchange_rate.upserted', $rate, null, $rate->toArray());

        return response()->json(['data' => $rate], 201);
    }
}
