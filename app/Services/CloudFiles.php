<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Deposit slips and the QR code. They are private: every reader goes through a controller that
 * checks who asks.
 */
class CloudFiles
{
    private const DISK = 'local';

    public function store(UploadedFile $file, string $folder): string
    {
        $path = $file->store($folder, self::DISK);

        return $path === false ? throw new RuntimeException('The uploaded file could not be saved.') : $path;
    }

    public function open(?string $path): StreamedResponse
    {
        abort_if($path === null || ! Storage::disk(self::DISK)->exists($path), 404, 'This file does not exist.');

        return Storage::disk(self::DISK)->response($path, headers: ['X-Content-Type-Options' => 'nosniff']);
    }

    public function delete(string $path): void
    {
        Storage::disk(self::DISK)->delete($path);
    }
}
