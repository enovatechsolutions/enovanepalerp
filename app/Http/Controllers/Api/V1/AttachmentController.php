<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdvanceTaxInstallment;
use App\Models\Attachment;
use App\Models\BankStatement;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Models\ExpenseClaim;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PayrollStatutoryDeposit;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\SharedBill;
use App\Models\User;
use App\Models\VatReturn;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    private const ALLOWED_TYPES = [
        'sales_invoice' => SalesInvoice::class,
        'purchase_invoice' => PurchaseInvoice::class,
        'credit_note' => CreditNote::class,
        'debit_note' => DebitNote::class,
        'payment' => Payment::class,
        'journal_entry' => JournalEntry::class,
        'employee' => Employee::class,
        'employment_contract' => EmploymentContract::class,
        'payroll_statutory_deposit' => PayrollStatutoryDeposit::class,
        'vat_return' => VatReturn::class,
        'advance_tax_installment' => AdvanceTaxInstallment::class,
        'expense_claim' => ExpenseClaim::class,
        'bank_statement' => BankStatement::class,
        'shared_bill' => SharedBill::class,
    ];

    private const TYPE_PERMISSIONS = [
        SalesInvoice::class => ['view' => 'sales.view', 'upload' => 'sales.create'],
        CreditNote::class => ['view' => 'sales.view', 'upload' => 'sales.create'],
        PurchaseInvoice::class => ['view' => 'purchases.view', 'upload' => 'purchases.create'],
        DebitNote::class => ['view' => 'purchases.view', 'upload' => 'purchases.create'],
        Payment::class => ['view' => 'payments.view', 'upload' => 'payments.post'],
        JournalEntry::class => ['view' => 'journals.view', 'upload' => 'journals.create'],
        Employee::class => ['view' => 'employees.view', 'upload' => 'employees.manage'],
        EmploymentContract::class => ['view' => 'employees.view', 'upload' => 'employees.manage'],
        PayrollStatutoryDeposit::class => ['view' => 'payroll.view', 'upload' => 'payroll.pay'],
        VatReturn::class => ['view' => 'vat_reports.view', 'upload' => 'vat_reports.finalize'],
        AdvanceTaxInstallment::class => ['view' => 'reports.view', 'upload' => 'payments.post'],
        ExpenseClaim::class => ['view' => 'reimbursements.view', 'upload' => 'reimbursements.create'],
        BankStatement::class => ['view' => 'reconciliation.view', 'upload' => 'reconciliation.manage'],
        SharedBill::class => ['view' => 'bills.view_archive|sales.view', 'upload' => 'bills.share'],
    ];

    /**
     * Statuses in which a record is still being prepared, so uploaders may remove their own files.
     * A type missing from here and from TYPES_WITHOUT_STATUS is final once created: only admins may delete.
     */
    private const DRAFT_STATUSES = [
        SalesInvoice::class => [SalesInvoice::STATUS_DRAFT],
        PurchaseInvoice::class => [PurchaseInvoice::STATUS_DRAFT],
        Payment::class => [Payment::STATUS_PENDING_CLEARANCE],
        JournalEntry::class => [JournalEntry::STATUS_DRAFT],
        EmploymentContract::class => ['draft'],
        VatReturn::class => ['draft'],
        AdvanceTaxInstallment::class => ['pending'],
        ExpenseClaim::class => [ExpenseClaim::STATUS_DRAFT],
        BankStatement::class => [BankStatement::STATUS_OPEN],
    ];

    private const TYPES_WITHOUT_STATUS = [Employee::class, SharedBill::class];

    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(self::ALLOWED_TYPES))],
            'id' => ['required', 'integer'],
        ]);

        $modelClass = self::ALLOWED_TYPES[$validated['type']];
        $this->authorizeModelType($request, $modelClass, 'view');

        $attachments = Attachment::with('uploader:id,name')
            ->where('attachable_type', $modelClass)
            ->where('attachable_id', $validated['id'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $attachments]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(self::ALLOWED_TYPES))],
            'id' => ['required', 'integer'],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,csv,xlsx'],
        ]);

        $modelClass = self::ALLOWED_TYPES[$validated['type']];
        $this->authorizeModelType($request, $modelClass, 'upload');
        $modelClass::findOrFail($validated['id']);

        $file = $request->file('file');
        $path = $file->store("attachments/{$validated['type']}/{$validated['id']}", 'local');

        $attachment = Attachment::create([
            'attachable_type' => $modelClass,
            'attachable_id' => $validated['id'],
            'file_name' => $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => Auth::id(),
            'created_at' => now(),
        ]);

        $this->auditLogger->log('attachment.uploaded', $attachment, null, [
            'file_name' => $attachment->file_name,
            'attachable_type' => $validated['type'],
            'attachable_id' => $validated['id'],
        ]);

        return response()->json(['data' => $attachment], 201);
    }

    public function download(Request $request, Attachment $attachment): StreamedResponse
    {
        $this->authorizeModelType($request, $attachment->attachable_type, 'view');

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->file_name);
    }

    public function view(Request $request, Attachment $attachment): StreamedResponse
    {
        $this->authorizeModelType($request, $attachment->attachable_type, 'view');

        if (! Storage::disk($attachment->disk)->exists($attachment->path)) {
            abort(404, 'Attachment file not found.');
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
    }

    public function destroy(Request $request, Attachment $attachment): JsonResponse
    {
        $this->authorizeModelType($request, $attachment->attachable_type, 'upload');
        $this->authorizeDeletion($request->user(), $attachment);

        DB::transaction(function () use ($attachment): void {
            $attachment->billShares()->delete();

            if (Storage::disk($attachment->disk)->exists($attachment->path)) {
                Storage::disk($attachment->disk)->delete($attachment->path);
            }

            $this->auditLogger->log('attachment.deleted', $attachment, [
                'file_name' => $attachment->file_name,
                'attachable_type' => $attachment->attachable_type,
                'attachable_id' => $attachment->attachable_id,
            ]);

            $attachment->delete();
        });

        return response()->json(['message' => 'Attachment deleted.']);
    }

    /**
     * Admins may delete any attachment except those on a finalized VAT return.
     * Everyone else may delete only their own uploads, and only while the record is a draft.
     */
    private function authorizeDeletion(User $user, Attachment $attachment): void
    {
        $type = $attachment->attachable_type;
        $status = $attachment->attachable?->status;

        if ($type === VatReturn::class && $status === 'finalized') {
            abort(422, 'Attachments on a finalized VAT return cannot be deleted.');
        }

        if ($user->hasRole('admin')) {
            return;
        }

        if ($attachment->uploaded_by !== $user->id) {
            abort(403, 'Only an administrator can delete attachments uploaded by another user.');
        }

        if (in_array($type, self::TYPES_WITHOUT_STATUS, true)) {
            return;
        }

        if (! in_array($status, self::DRAFT_STATUSES[$type] ?? [], true)) {
            abort(422, 'This record is no longer a draft, so only an administrator can delete its attachments.');
        }
    }

    private function authorizeModelType(Request $request, string $modelClass, string $action): void
    {
        $required = self::TYPE_PERMISSIONS[$modelClass][$action] ?? null;
        $user = $request->user();
        $allowed = $required && $user && collect(explode('|', $required))
            ->contains(fn (string $perm): bool => $user->hasPermission(trim($perm)));

        if (! $allowed) {
            abort(403, "Forbidden: missing required permission [{$required}] for attachment resource.");
        }
    }
}
