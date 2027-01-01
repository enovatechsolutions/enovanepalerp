<?php

namespace App\Services;

use App\Mail\ClientBillOtpMail;
use App\Mail\ClientBillShareMail;
use App\Models\Attachment;
use App\Models\BillShare;
use App\Models\BillShareLink;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\SharedBill;
use App\Support\BikramSambatCalendar;
use App\Support\CompanyContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillShareService
{
    private const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $context,
        private readonly CompanySender $sender,
        private readonly AttachmentStorage $storage,
    ) {}

    public function generateRandomCode(int $length = 8): string
    {
        $alphabetLength = strlen(self::PASSWORD_ALPHABET);
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::PASSWORD_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return $code;
    }

    /**
     * Create a standalone client-shareable bill with an uploaded attachment and optional share link.
     *
     * @param  array<string, mixed>  $data
     * @return array{shared_bill: SharedBill, attachment: Attachment, share: ?BillShare, plain_password: ?string, share_url: ?string}
     */
    public function createSharedBill(array $data, UploadedFile $file): array
    {
        return DB::transaction(function () use ($data, $file): array {
            $client = isset($data['client_id']) ? Client::find($data['client_id']) : null;
            $billDate = $data['bill_date'] ?? now()->toDateString();
            $bs = BikramSambatCalendar::adToBs((string) $billDate);

            $recipientName = trim((string) ($data['recipient_name'] ?? $client?->name ?? ''));
            if ($recipientName === '') {
                throw new InvalidArgumentException('Recipient or client name is required.');
            }

            $recipientEmail = isset($data['recipient_email']) && trim((string) $data['recipient_email']) !== ''
                ? trim((string) $data['recipient_email'])
                : $client?->email;

            $sharedBill = SharedBill::create([
                'title' => trim((string) $data['title']),
                'reference_no' => isset($data['reference_no']) && trim((string) $data['reference_no']) !== ''
                    ? trim((string) $data['reference_no'])
                    : null,
                'bill_date' => $billDate,
                'bs_date' => $bs['formatted'],
                'bs_period' => $bs['vat_period'],
                'client_id' => $client?->id,
                'recipient_name' => $recipientName,
                'recipient_email' => $recipientEmail,
                'amount_npr' => isset($data['amount_npr']) && $data['amount_npr'] !== ''
                    ? Money::normalize($data['amount_npr'], 4)
                    : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $attachment = $this->storage->store($sharedBill, $file);

            $this->auditLogger->log('shared_bill.created', $sharedBill, null, [
                'title' => $sharedBill->title,
                'file_name' => $attachment->file_name,
            ]);

            $shareResult = null;
            if (! empty($data['share_immediately'])) {
                $shareResult = $this->createShare($attachment, [
                    'recipient_name' => $recipientName,
                    'recipient_email' => $recipientEmail,
                    'expires_in_days' => $data['expires_in_days'] ?? 15,
                    'require_email_otp' => (bool) ($data['require_email_otp'] ?? false),
                    'send_email' => (bool) ($data['send_email'] ?? false),
                ]);
            }

            return [
                'shared_bill' => $sharedBill->fresh(['client', 'creator:id,name', 'attachments.billShares', 'latestShare']),
                'attachment' => $attachment,
                'share' => $shareResult['share'] ?? null,
                'plain_password' => $shareResult['plain_password'] ?? null,
                'share_url' => $shareResult['share_url'] ?? null,
            ];
        });
    }

    /**
     * Create a new password-protected client share link for a Sales Invoice or Shared Bill attachment.
     *
     * @param  array<string, mixed>  $options
     * @return array{share: BillShare, plain_password: ?string, share_url: string, email_sent: bool}
     */
    public function createShare(Attachment $attachment, array $options = []): array
    {
        $context = $this->resolveShareableContext($attachment);

        $requireOtp = (bool) ($options['require_email_otp'] ?? false);
        $recipientName = trim((string) ($options['recipient_name'] ?? $context['recipient_name'] ?? 'Client'));
        $recipientEmail = isset($options['recipient_email']) && trim((string) $options['recipient_email']) !== ''
            ? trim((string) $options['recipient_email'])
            : $context['recipient_email'];

        if ($requireOtp && ! $recipientEmail) {
            throw new InvalidArgumentException('Recipient email is required when Email OTP mode is enabled.');
        }

        $plainPassword = $requireOtp ? null : $this->generateRandomCode(8);
        $hashedSecret = Hash::make($plainPassword ?? Str::random(24));

        $expiresDays = isset($options['expires_in_days']) && (int) $options['expires_in_days'] > 0
            ? min((int) $options['expires_in_days'], 365)
            : 15;
        $expiresAt = CarbonImmutable::now()->addDays($expiresDays);

        $share = DB::transaction(function () use (
            $attachment,
            $context,
            $recipientName,
            $recipientEmail,
            $hashedSecret,
            $requireOtp,
            $expiresAt
        ): BillShare {
            BillShare::where('attachment_id', $attachment->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $share = BillShare::create([
                'attachment_id' => $attachment->id,
                'sales_invoice_id' => $context['sales_invoice_id'],
                'shared_bill_id' => $context['shared_bill_id'],
                'client_id' => $context['client_id'],
                'recipient_name' => $recipientName,
                'recipient_email' => $recipientEmail,
                'share_token' => Str::random(40),
                'password_hash' => $hashedSecret,
                'require_email_otp' => $requireOtp,
                'expires_at' => $expiresAt,
                'shared_by' => Auth::id(),
            ]);

            BillShareLink::create([
                'token_hash' => BillShareLink::hashToken($share->share_token),
                'company_id' => $this->context->id(),
            ]);

            $this->auditLogger->log('bill_share.created', $share, null, [
                'attachment_id' => $attachment->id,
                'recipient_name' => $recipientName,
                'require_email_otp' => $requireOtp,
                'expires_at' => $expiresAt->toIso8601String(),
            ]);

            return $share;
        });

        $shareUrl = $this->buildPublicShareUrl($share);
        $emailSent = false;

        if (! empty($options['send_email'])) {
            if (! $recipientEmail) {
                throw new InvalidArgumentException('Recipient email address is required to send email.');
            }
            $this->dispatchShareEmail($share, $attachment, $context, $plainPassword, $shareUrl);
            $emailSent = true;
        }

        return [
            'share' => $this->appendShareState($share),
            'plain_password' => $plainPassword,
            'share_url' => $shareUrl,
            'email_sent' => $emailSent,
        ];
    }

    /**
     * Generate a fresh random password on an existing active share link (and optionally email it).
     *
     * @param  array<string, mixed>  $options
     * @return array{share: BillShare, plain_password: ?string, share_url: string, email_sent: bool}
     */
    public function rotatePassword(BillShare $share, array $options = []): array
    {
        if ($share->isRevoked()) {
            throw new LogicException('Cannot regenerate password for a revoked share link. Create a new share instead.');
        }

        $attachment = $share->attachment()->firstOrFail();
        $context = $this->resolveShareableContext($attachment);

        $recipientEmail = isset($options['recipient_email']) && trim((string) $options['recipient_email']) !== ''
            ? trim((string) $options['recipient_email'])
            : $share->recipient_email;

        if ($share->require_email_otp && ! $recipientEmail) {
            throw new InvalidArgumentException('Recipient email is required for OTP-protected shares.');
        }

        $plainPassword = $share->require_email_otp ? null : $this->generateRandomCode(8);

        $updatePayload = [
            'recipient_email' => $recipientEmail,
            'password_hash' => Hash::make($plainPassword ?? Str::random(24)),
            'otp_code_hash' => null,
            'otp_expires_at' => null,
        ];

        if (isset($options['expires_in_days']) && (int) $options['expires_in_days'] > 0) {
            $updatePayload['expires_at'] = CarbonImmutable::now()->addDays(min((int) $options['expires_in_days'], 365));
        }

        $share->update($updatePayload);
        $share->refresh();

        $this->auditLogger->log('bill_share.password_rotated', $share, null, [
            'attachment_id' => $attachment->id,
            'require_email_otp' => $share->require_email_otp,
        ]);

        $shareUrl = $this->buildPublicShareUrl($share);
        $emailSent = false;

        if (! empty($options['send_email'])) {
            if (! $recipientEmail) {
                throw new InvalidArgumentException('Recipient email address is required to send email.');
            }
            $this->dispatchShareEmail($share, $attachment, $context, $plainPassword, $shareUrl);
            $emailSent = true;
        }

        return [
            'share' => $this->appendShareState($share),
            'plain_password' => $plainPassword,
            'share_url' => $shareUrl,
            'email_sent' => $emailSent,
        ];
    }

    public function revokeShare(BillShare $share): BillShare
    {
        if ($share->isRevoked()) {
            return $this->appendShareState($share);
        }

        $share->update(['revoked_at' => now()]);
        $this->auditLogger->log('bill_share.revoked', $share, null, [
            'attachment_id' => $share->attachment_id,
        ]);

        return $this->appendShareState($share->fresh());
    }

    public function deleteSharedBill(SharedBill $sharedBill): void
    {
        DB::transaction(function () use ($sharedBill): void {
            foreach ($sharedBill->attachments()->get() as $attachment) {
                $this->storage->delete($attachment);
            }

            $this->auditLogger->log('shared_bill.deleted', $sharedBill, [
                'title' => $sharedBill->title,
                'recipient_name' => $sharedBill->recipient_name,
            ]);

            $sharedBill->delete();
        });
    }

    /**
     * Build the combined Sales, Purchase, and Standalone Shared Bills archive for Admin & Accountant.
     *
     * @param  array{source_type?: ?string, vat_period?: ?string, search?: ?string}  $filters
     * @return array{rows: array<int, array<string, mixed>>, summary: array<string, int>}
     */
    public function archive(array $filters = []): array
    {
        $sourceType = $filters['source_type'] ?? 'all';
        $vatPeriod = isset($filters['vat_period']) && trim((string) $filters['vat_period']) !== ''
            ? trim((string) $filters['vat_period'])
            : null;
        $search = isset($filters['search']) && trim((string) $filters['search']) !== ''
            ? mb_strtolower(trim((string) $filters['search']))
            : null;

        $allowedMap = [
            'sales_invoice' => SalesInvoice::class,
            'purchase_invoice' => PurchaseInvoice::class,
            'shared_bill' => SharedBill::class,
        ];

        $queryClasses = $sourceType !== 'all' && isset($allowedMap[$sourceType])
            ? [$allowedMap[$sourceType]]
            : array_values($allowedMap);

        $attachments = Attachment::with(['uploader:id,name', 'billShares'])
            ->whereIn('attachable_type', $queryClasses)
            ->orderByDesc('id')
            ->get();

        $salesIds = $attachments->where('attachable_type', SalesInvoice::class)->pluck('attachable_id')->unique()->values()->all();
        $purchaseIds = $attachments->where('attachable_type', PurchaseInvoice::class)->pluck('attachable_id')->unique()->values()->all();
        $sharedIds = $attachments->where('attachable_type', SharedBill::class)->pluck('attachable_id')->unique()->values()->all();

        $salesMap = $salesIds
            ? SalesInvoice::with('client:id,name,email,pan_number')->whereIn('id', $salesIds)->get()->keyBy('id')
            : collect();
        $purchaseMap = $purchaseIds
            ? PurchaseInvoice::with('vendor:id,name,pan_number')->whereIn('id', $purchaseIds)->get()->keyBy('id')
            : collect();
        $sharedMap = $sharedIds
            ? SharedBill::with(['client:id,name,email', 'attachments'])->whereIn('id', $sharedIds)->get()->keyBy('id')
            : collect();

        $user = Auth::user();
        $isAdmin = $user->hasRole('admin');

        $rows = [];
        $summary = [
            'sales_count' => 0,
            'purchase_count' => 0,
            'shared_count' => 0,
            'active_shares_count' => 0,
        ];

        foreach ($attachments as $att) {
            $row = $this->formatArchiveRow($att, $salesMap, $purchaseMap, $sharedMap);
            if (! $row) {
                continue;
            }

            $row['can_delete'] = $row['source_type'] === 'shared_bill'
                && ($isAdmin || $sharedMap->get($row['entity_id'])->belongsOnlyTo($user));

            if ($vatPeriod && ($row['bs_period'] ?? null) !== $vatPeriod) {
                continue;
            }

            if ($search) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $row['reference_no'] ?? '',
                    $row['title'] ?? '',
                    $row['party_name'] ?? '',
                    $row['file_name'] ?? '',
                    $row['bs_date'] ?? '',
                ])));
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            if ($row['source_type'] === 'sales_invoice') {
                $summary['sales_count']++;
            } elseif ($row['source_type'] === 'purchase_invoice') {
                $summary['purchase_count']++;
            } elseif ($row['source_type'] === 'shared_bill') {
                $summary['shared_count']++;
            }

            if (($row['latest_share']['status'] ?? null) === 'active') {
                $summary['active_shares_count']++;
            }

            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'summary' => $summary,
        ];
    }

    /**
     * What anyone holding the link may see before unlocking: who sent it, whether it still works, and how to unlock it.
     * Bill details are returned by unlock() only, because a forwarded or leaked link must not disclose them.
     *
     * @return array<string, mixed>
     */
    public function publicMetadata(string $token): array
    {
        return $this->openLink($token, function (BillShare $share): array {
            $settings = CompanySetting::current();
            $status = $share->effectiveStatus();
            $metadata = [
                ...Arr::except($this->sender->details(), 'company_email'),
                'pan_number' => $settings?->pan_number,
                'address' => $settings?->address_line_1,
                'phone' => $settings?->phone,
                'status' => $status,
            ];

            if ($status !== 'active') {
                return $metadata;
            }

            return [
                ...$metadata,
                'expires_at' => $share->expires_at?->toIso8601String(),
                'require_email_otp' => $share->require_email_otp,
                'masked_email' => $share->require_email_otp ? $this->maskEmail($share->recipient_email) : null,
            ];
        });
    }

    /**
     * Generate & email a single-use random 6-character OTP code when OTP mode is enabled.
     *
     * @return array{message: string, masked_email: ?string}
     */
    public function requestOtp(string $token): array
    {
        return $this->openLink($token, function (BillShare $share): array {
            $this->assertShareAccessible($share);

            if (! $share->require_email_otp) {
                throw new LogicException('This share uses an assigned access password rather than email OTP.');
            }

            if (! $share->recipient_email) {
                throw new LogicException('No recipient email is configured on this bill share.');
            }

            $otp = $this->generateRandomCode(6);
            $share->update([
                'otp_code_hash' => Hash::make($otp),
                'otp_expires_at' => CarbonImmutable::now()->addMinutes(10),
            ]);

            Mail::to($share->recipient_email)->send(new ClientBillOtpMail([
                ...$this->sender->details(),
                'title' => $this->extractDocumentDetails($share->attachment, $share)['title'],
                'otp_code' => $otp,
            ]));

            return [
                'message' => 'A fresh one-time verification code has been emailed.',
                'masked_email' => $this->maskEmail($share->recipient_email),
            ];
        });
    }

    /**
     * Verify password (or OTP) and return the bill details with short-lived signed URLs for view and download.
     *
     * @return array<string, mixed>
     */
    public function unlock(string $token, string $password, ?string $ipAddress = null): array
    {
        return $this->openLink($token, function (BillShare $share) use ($password, $ipAddress): array {
            $this->assertShareAccessible($share);

            $attachment = $share->attachment;
            $normalizedInput = strtoupper(trim($password));

            if ($share->require_email_otp) {
                if (! $share->otp_code_hash || ! $share->otp_expires_at || $share->otp_expires_at->isPast()) {
                    throw new InvalidArgumentException('One-time code has expired or not been requested yet.');
                }

                if (! Hash::check($normalizedInput, $share->otp_code_hash) && ! Hash::check(trim($password), $share->otp_code_hash)) {
                    throw new InvalidArgumentException('Invalid one-time verification code.');
                }

                $share->otp_code_hash = null;
                $share->otp_expires_at = null;
            } else {
                if (! Hash::check(trim($password), $share->password_hash) && ! Hash::check($normalizedInput, $share->password_hash)) {
                    throw new InvalidArgumentException('Invalid access password.');
                }
            }

            $share->view_count = $share->view_count + 1;
            $share->last_viewed_at = now();
            $share->last_viewed_ip = $ipAddress;
            $share->save();

            $this->auditLogger->log('bill_share.viewed', $share, null, [
                'attachment_id' => $attachment->id,
                'view_count' => $share->view_count,
                'ip_address' => $ipAddress,
            ]);

            $expiresAt = CarbonImmutable::now()->addMinutes(15);

            return [
                ...$this->extractDocumentDetails($attachment, $share),
                'recipient_name' => $share->recipient_name,
                'file_name' => $attachment->file_name,
                'mime_type' => $attachment->mime_type,
                'size_bytes' => $attachment->size_bytes,
                'expires_in_minutes' => 15,
                'view_url' => URL::temporarySignedRoute('public.bill-shares.stream', $expiresAt, [
                    'token' => $share->share_token,
                ]),
                'download_url' => URL::temporarySignedRoute('public.bill-shares.stream', $expiresAt, [
                    'token' => $share->share_token,
                    'download' => 1,
                ]),
            ];
        });
    }

    /**
     * The file is sent after this method returned, when the company is no longer selected. The
     * response therefore takes everything it needs from the records now and only reads the file later.
     */
    public function streamPublicFile(string $token, bool $download = false): StreamedResponse
    {
        return $this->openLink($token, function (BillShare $share) use ($download): StreamedResponse {
            $this->assertShareAccessible($share);

            $attachment = $share->attachment;

            if (! Storage::disk($attachment->disk)->exists($attachment->path)) {
                abort(404, 'Stored file is missing.');
            }

            if ($download) {
                $share->increment('download_count');

                return Storage::disk($attachment->disk)->download(
                    $attachment->path,
                    $attachment->file_name,
                    ['X-Content-Type-Options' => 'nosniff']
                );
            }

            return Storage::disk($attachment->disk)->response(
                $attachment->path,
                $attachment->file_name,
                [
                    'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
                    'Content-Disposition' => 'inline; filename="'.addslashes($attachment->file_name).'"',
                    'X-Content-Type-Options' => 'nosniff',
                ]
            );
        });
    }

    /**
     * Runs a request of a public link in the company that shared the bill. Only the link decides
     * which company that is. An unknown link and one of an inactive company get the same answer.
     *
     * @template TResult
     *
     * @param  Closure(BillShare): TResult  $callback
     * @return TResult
     */
    private function openLink(string $token, Closure $callback): mixed
    {
        $company = BillShareLink::activeCompany($token);
        abort_if($company === null, 404, 'Shared bill is unavailable.');

        return $this->context->run($company, function () use ($token, $callback): mixed {
            $share = BillShare::with(['attachment', 'salesInvoice', 'sharedBill'])->where('share_token', $token)->first();
            $canBeShared = in_array($share?->attachment?->attachable_type, [SalesInvoice::class, SharedBill::class], true);
            abort_unless($canBeShared, 404, 'Shared bill is unavailable.');

            return $callback($share);
        });
    }

    /**
     * @return array{sales_invoice_id: ?int, shared_bill_id: ?int, client_id: ?int, recipient_name: ?string, recipient_email: ?string, title: string, reference_no: ?string, bill_date: ?string, bs_date: ?string, amount_npr: ?string}
     */
    private function resolveShareableContext(Attachment $attachment): array
    {
        if ($attachment->attachable_type === SalesInvoice::class) {
            $invoice = SalesInvoice::with('client')->findOrFail($attachment->attachable_id);

            return [
                'sales_invoice_id' => $invoice->id,
                'shared_bill_id' => null,
                'client_id' => $invoice->client_id,
                'recipient_name' => $invoice->client?->name,
                'recipient_email' => $invoice->client?->email,
                'title' => "Sales Invoice {$invoice->invoice_number}",
                'reference_no' => $invoice->invoice_number,
                'bill_date' => $invoice->invoice_date?->format('Y-m-d'),
                'bs_date' => $invoice->bs_date,
                'amount_npr' => Money::normalize($invoice->base_grand_total, 2),
            ];
        }

        if ($attachment->attachable_type === SharedBill::class) {
            $bill = SharedBill::with('client')->findOrFail($attachment->attachable_id);

            return [
                'sales_invoice_id' => null,
                'shared_bill_id' => $bill->id,
                'client_id' => $bill->client_id,
                'recipient_name' => $bill->recipient_name,
                'recipient_email' => $bill->recipient_email ?? $bill->client?->email,
                'title' => $bill->title,
                'reference_no' => $bill->reference_no,
                'bill_date' => $bill->bill_date?->format('Y-m-d'),
                'bs_date' => $bill->bs_date,
                'amount_npr' => $bill->amount_npr !== null ? Money::normalize($bill->amount_npr, 2) : null,
            ];
        }

        throw new LogicException('Only Sales Invoices and Client Shared Bills can be shared externally. Purchase Bills remain internal.');
    }

    private function assertShareAccessible(BillShare $share): void
    {
        if ($share->isRevoked()) {
            abort(410, 'This shared bill link has been revoked by the sender.');
        }

        if ($share->isExpired()) {
            abort(410, 'This shared bill link has expired.');
        }
    }

    private function buildPublicShareUrl(BillShare $share): string
    {
        return rtrim((string) config('app.url'), '/').'/shared-bill/'.$share->share_token;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dispatchShareEmail(
        BillShare $share,
        Attachment $attachment,
        array $context,
        ?string $plainPassword,
        string $shareUrl,
    ): void {
        Mail::to($share->recipient_email)->send(new ClientBillShareMail([
            ...$this->sender->details(),
            'recipient_name' => $share->recipient_name,
            'title' => $context['title'],
            'reference_no' => $context['reference_no'],
            'bill_date' => $context['bill_date'],
            'bs_date' => $context['bs_date'],
            'amount_npr' => $context['amount_npr'],
            'file_name' => $attachment->file_name,
            'share_url' => $shareUrl,
            'plain_password' => $plainPassword,
            'require_email_otp' => $share->require_email_otp,
            'expires_at' => $share->expires_at?->format('Y-m-d H:i'),
        ]));

        $this->auditLogger->log('bill_share.emailed', $share, null, [
            'recipient_email' => $share->recipient_email,
        ]);
    }

    private function appendShareState(BillShare $share): BillShare
    {
        $share->setAttribute('status', $share->effectiveStatus());
        $share->setAttribute('share_url', $this->buildPublicShareUrl($share));

        return $share;
    }

    /**
     * @return array{title: string, reference_no: ?string, bill_date: ?string, bs_date: ?string, amount_npr: ?string}
     */
    private function extractDocumentDetails(Attachment $attachment, BillShare $share): array
    {
        if ($attachment->attachable_type === SalesInvoice::class && $share->salesInvoice) {
            $inv = $share->salesInvoice;

            return [
                'title' => "Sales Invoice {$inv->invoice_number}",
                'reference_no' => $inv->invoice_number,
                'bill_date' => $inv->invoice_date?->format('Y-m-d'),
                'bs_date' => $inv->bs_date,
                'amount_npr' => Money::normalize($inv->base_grand_total, 2),
            ];
        }

        if ($attachment->attachable_type === SharedBill::class && $share->sharedBill) {
            $bill = $share->sharedBill;

            return [
                'title' => $bill->title,
                'reference_no' => $bill->reference_no,
                'bill_date' => $bill->bill_date?->format('Y-m-d'),
                'bs_date' => $bill->bs_date,
                'amount_npr' => $bill->amount_npr !== null ? Money::normalize($bill->amount_npr, 2) : null,
            ];
        }

        return [
            'title' => $attachment->file_name,
            'reference_no' => null,
            'bill_date' => null,
            'bs_date' => null,
            'amount_npr' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatArchiveRow(
        Attachment $att,
        mixed $salesMap,
        mixed $purchaseMap,
        mixed $sharedMap,
    ): ?array {
        $latestShare = $att->billShares->first();
        $shareSummary = $latestShare ? [
            'id' => $latestShare->id,
            'status' => $latestShare->effectiveStatus(),
            'share_url' => $this->buildPublicShareUrl($latestShare),
            'recipient_name' => $latestShare->recipient_name,
            'recipient_email' => $latestShare->recipient_email,
            'require_email_otp' => $latestShare->require_email_otp,
            'expires_at' => $latestShare->expires_at?->toIso8601String(),
            'revoked_at' => $latestShare->revoked_at?->toIso8601String(),
            'view_count' => $latestShare->view_count,
            'download_count' => $latestShare->download_count,
            'last_viewed_at' => $latestShare->last_viewed_at?->toIso8601String(),
        ] : null;

        if ($att->attachable_type === SalesInvoice::class) {
            /** @var SalesInvoice|null $inv */
            $inv = $salesMap->get($att->attachable_id);
            if (! $inv) {
                return null;
            }

            return [
                'attachment_id' => $att->id,
                'source_type' => 'sales_invoice',
                'source_label' => 'Sales Bill',
                'entity_id' => $inv->id,
                'title' => "Sales Invoice {$inv->invoice_number}",
                'reference_no' => $inv->invoice_number,
                'party_name' => $inv->client?->name ?? 'Client',
                'party_email' => $inv->client?->email,
                'bill_date' => $inv->invoice_date?->format('Y-m-d'),
                'bs_date' => $inv->bs_date,
                'bs_period' => $inv->vat_period,
                'amount_npr' => $inv->base_grand_total,
                'doc_status' => $inv->status,
                'file_name' => $att->file_name,
                'mime_type' => $att->mime_type,
                'size_bytes' => $att->size_bytes,
                'uploaded_by' => $att->uploader?->name,
                'uploaded_at' => $att->created_at?->toIso8601String(),
                'can_share' => true,
                'latest_share' => $shareSummary,
            ];
        }

        if ($att->attachable_type === PurchaseInvoice::class) {
            /** @var PurchaseInvoice|null $bill */
            $bill = $purchaseMap->get($att->attachable_id);
            if (! $bill) {
                return null;
            }

            return [
                'attachment_id' => $att->id,
                'source_type' => 'purchase_invoice',
                'source_label' => 'Purchase Bill',
                'entity_id' => $bill->id,
                'title' => "Purchase {$bill->bill_number}",
                'reference_no' => $bill->vendor_invoice_number ?: $bill->bill_number,
                'party_name' => $bill->vendor?->name ?? 'Vendor',
                'party_email' => null,
                'bill_date' => $bill->bill_date?->format('Y-m-d'),
                'bs_date' => $bill->bs_date,
                'bs_period' => $bill->vat_period,
                'amount_npr' => $bill->base_grand_total,
                'doc_status' => $bill->status,
                'file_name' => $att->file_name,
                'mime_type' => $att->mime_type,
                'size_bytes' => $att->size_bytes,
                'uploaded_by' => $att->uploader?->name,
                'uploaded_at' => $att->created_at?->toIso8601String(),
                'can_share' => false,
                'latest_share' => null,
            ];
        }

        if ($att->attachable_type === SharedBill::class) {
            /** @var SharedBill|null $sb */
            $sb = $sharedMap->get($att->attachable_id);
            if (! $sb) {
                return null;
            }

            return [
                'attachment_id' => $att->id,
                'source_type' => 'shared_bill',
                'source_label' => 'Quick Shared Bill',
                'entity_id' => $sb->id,
                'title' => $sb->title,
                'reference_no' => $sb->reference_no ?? "SB-{$sb->id}",
                'party_name' => $sb->recipient_name,
                'party_email' => $sb->recipient_email ?? $sb->client?->email,
                'bill_date' => $sb->bill_date?->format('Y-m-d'),
                'bs_date' => $sb->bs_date,
                'bs_period' => $sb->bs_period,
                'amount_npr' => $sb->amount_npr,
                'doc_status' => 'standalone',
                'file_name' => $att->file_name,
                'mime_type' => $att->mime_type,
                'size_bytes' => $att->size_bytes,
                'uploaded_by' => $att->uploader?->name,
                'uploaded_at' => $att->created_at?->toIso8601String(),
                'can_share' => true,
                'latest_share' => $shareSummary,
            ];
        }

        return null;
    }

    private function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));

        return "{$prefix}***@{$domain}";
    }
}
