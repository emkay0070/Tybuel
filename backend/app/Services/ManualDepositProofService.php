<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private storage & streaming handler for optional manual-deposit proofs.
 *
 * Files are written strictly to the private `local` disk (`storage/app/private`),
 * never exposed via public URLs, validated by extension + actual MIME type,
 * stored with server-generated UUID filenames, and streamed only after explicit
 * backend authorization checks.
 */
class ManualDepositProofService
{
    public const PRIVATE_DISK = 'local';
    public const BASE_DIRECTORY = 'manual-deposit-proofs';
    public const MAX_SIZE_KB = 5120; // 5 MB

    private const ALLOWED_MIME_TO_EXT = [
        'image/jpeg'      => 'jpg',
        'image/pjpeg'     => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];

    public function store(UploadedFile $file, string $domain, string $invoiceId): string
    {
        if (!in_array($domain, ['organization', 'specialist'], true)) {
            throw ValidationException::withMessages([
                'proof' => ['Invalid billing domain for proof upload.'],
            ]);
        }

        $detectedMime = strtolower((string) $file->getMimeType());
        if (!array_key_exists($detectedMime, self::ALLOWED_MIME_TO_EXT)) {
            throw ValidationException::withMessages([
                'proof' => ['Proof of payment must be a valid JPEG, PNG, or PDF file.'],
            ]);
        }

        $maxBytes = self::MAX_SIZE_KB * 1024;
        if (($file->getSize() ?? 0) <= 0 || ($file->getSize() ?? 0) > $maxBytes) {
            throw ValidationException::withMessages([
                'proof' => ['Proof of payment must not exceed 5 MB.'],
            ]);
        }

        $ext = self::ALLOWED_MIME_TO_EXT[$detectedMime];
        $safeInvoiceId = preg_replace('/[^a-zA-Z0-9\-]/', '', $invoiceId) ?: 'invoice';
        $directory = self::BASE_DIRECTORY . "/{$domain}/{$safeInvoiceId}";
        $filename = (string) Str::uuid() . '.' . $ext;

        $storedPath = $file->storeAs($directory, $filename, self::PRIVATE_DISK);

        if (!$storedPath) {
            throw new \RuntimeException('Failed to store payment proof securely.');
        }

        return $storedPath;
    }

    public function stream(?string $proofReference, string $downloadBaseName = 'payment-proof'): StreamedResponse
    {
        if (
            !$proofReference
            || str_contains($proofReference, '..')
            || !str_starts_with($proofReference, self::BASE_DIRECTORY . '/')
            || !Storage::disk(self::PRIVATE_DISK)->exists($proofReference)
        ) {
            abort(404, 'Proof of payment not found.');
        }

        $ext = pathinfo($proofReference, PATHINFO_EXTENSION) ?: 'bin';
        $safeName = (preg_replace('/[^a-zA-Z0-9_\-]/', '-', $downloadBaseName) ?: 'payment-proof') . '.' . $ext;

        return Storage::disk(self::PRIVATE_DISK)->response($proofReference, $safeName, [
            'Content-Disposition'    => 'inline; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store, no-cache',
        ]);
    }
}
