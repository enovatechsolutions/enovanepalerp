<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CloudSetting;
use App\Services\CloudFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Prices and payment details that the operator of a cloud server shows to every company.
 */
class OperatorSettingController extends Controller
{
    private const PRICE_RULES = ['nullable', 'numeric', 'decimal:0,2', 'min:1', 'max:9999999'];

    public function __construct(private readonly CloudFiles $files) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => CloudSetting::current()->details()]);
    }

    /**
     * A POST, because PHP reads uploaded files from no other method.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operator_name' => ['required', 'string', 'max:200'],
            'contact_email' => ['required', 'email', 'max:150'],
            'monthly_price' => self::PRICE_RULES,
            'yearly_price' => self::PRICE_RULES,
            'bank_name' => ['nullable', 'string', 'max:150'],
            'bank_branch' => ['nullable', 'string', 'max:150'],
            'account_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'qr' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp'],
            'remove_qr' => ['boolean'],
        ]);

        $settings = CloudSetting::current();
        $previousQr = $settings->qr_path;
        $changes = Arr::only($validated, CloudSetting::DETAILS);

        if ($request->hasFile('qr')) {
            $changes['qr_path'] = $this->files->store($request->file('qr'), 'cloud');
        } elseif ($request->boolean('remove_qr')) {
            $changes['qr_path'] = null;
        }

        $settings->update($changes);

        if ($previousQr !== null && $settings->qr_path !== $previousQr) {
            $this->files->delete($previousQr);
        }

        return response()->json(['data' => $settings->details()]);
    }

    public function qr(): StreamedResponse
    {
        return $this->files->open(CloudSetting::current()->qr_path);
    }
}
