<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\BillShare;
use App\Models\SharedBill;
use App\Services\BillShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillShareController extends Controller
{
    public function __construct(private readonly BillShareService $service) {}

    public function archive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_type' => ['nullable', 'in:all,sales_invoice,purchase_invoice,shared_bill'],
            'vat_period' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'data' => $this->service->archive($validated),
        ]);
    }

    public function sharedBillsIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');
        $bills = SharedBill::with(['client:id,code,name,email', 'creator:id,name', 'attachments.billShares'])
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (SharedBill $bill) use ($user, $isAdmin): SharedBill {
                $bill->setAttribute('can_delete', $isAdmin || $bill->belongsOnlyTo($user));
                foreach ($bill->attachments as $att) {
                    foreach ($att->billShares as $share) {
                        $share->setAttribute('status', $share->effectiveStatus());
                    }
                }

                return $bill;
            });

        return response()->json(['data' => $bills]);
    }

    public function storeSharedBill(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'bill_date' => ['nullable', 'date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'amount_npr' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,csv,xlsx'],
            'share_immediately' => ['nullable', 'boolean'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'require_email_otp' => ['nullable', 'boolean'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->service->createSharedBill($validated, $request->file('file'));

            return response()->json(['data' => $result], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroySharedBill(Request $request, SharedBill $sharedBill): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('admin') && ! $sharedBill->belongsOnlyTo($user)) {
            abort(403, 'Only an administrator can delete a shared bill created by another user or holding their attachments.');
        }

        $this->service->deleteSharedBill($sharedBill);

        return response()->json(['message' => 'Shared bill and associated share links deleted.']);
    }

    public function storeShare(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'attachment_id' => ['required', 'integer', 'exists:attachments,id'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'require_email_otp' => ['nullable', 'boolean'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        $attachment = Attachment::findOrFail($validated['attachment_id']);

        try {
            $result = $this->service->createShare($attachment, $validated);

            return response()->json(['data' => $result], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function rotatePassword(Request $request, BillShare $billShare): JsonResponse
    {
        $validated = $request->validate([
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->service->rotatePassword($billShare, $validated);

            return response()->json(['data' => $result]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function revoke(BillShare $billShare): JsonResponse
    {
        return response()->json([
            'data' => $this->service->revokeShare($billShare),
        ]);
    }

    public function publicShow(string $token): JsonResponse
    {
        return response()->json([
            'data' => $this->service->publicMetadata($token),
        ]);
    }

    public function publicRequestOtp(string $token): JsonResponse
    {
        try {
            return response()->json([
                'data' => $this->service->requestOtp($token),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function publicUnlock(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'max:64'],
        ]);

        try {
            return response()->json([
                'data' => $this->service->unlock($token, $validated['password'], $request->ip()),
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function publicStream(Request $request, string $token): StreamedResponse
    {
        $download = $request->boolean('download');

        return $this->service->streamPublicFile($token, $download);
    }
}
