<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\BillShareLink;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Saves and removes the files of records. Each company has its own folder, named by its public id.
 */
class AttachmentStorage
{
    private const DISK = 'local';

    public function __construct(private readonly CompanyContext $context) {}

    public function store(Model $record, UploadedFile $file): Attachment
    {
        $type = Str::snake(class_basename($record));
        $path = $file->store("companies/{$this->context->currentOrFail()->ulid}/attachments/{$type}/{$record->getKey()}", self::DISK);

        if ($path === false) {
            throw new RuntimeException('The uploaded file could not be saved.');
        }

        return Attachment::create([
            'attachable_type' => $record::class,
            'attachable_id' => $record->getKey(),
            'file_name' => $file->getClientOriginalName(),
            'disk' => self::DISK,
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * Also ends every public link to the file. The file itself goes last, because a transaction
     * that fails can bring back the records but not the file.
     */
    public function delete(Attachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            $tokens = $attachment->billShares()->pluck('share_token');

            BillShareLink::whereKey($tokens->map(BillShareLink::hashToken(...)))
                ->where('company_id', $this->context->id())
                ->delete();
            $attachment->billShares()->delete();
            $attachment->delete();

            DB::afterCommit(fn () => Storage::disk($attachment->disk)->delete($attachment->path));
        });
    }
}
