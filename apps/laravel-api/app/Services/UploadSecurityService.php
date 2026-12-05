<?php

namespace App\Services;

class UploadSecurityService
{
    public const MAX_UPLOAD_SIZE_BYTES = 5 * 1024 * 1024; // 5 MB

    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'application/pdf',
    ];

    public const ALLOWED_EXTENSIONS = [
        '.jpg',
        '.jpeg',
        '.png',
        '.webp',
        '.gif',
        '.pdf',
    ];

    /**
     * Validates uploaded file bytes against size, extension, MIME, and binary magic bytes.
     */
    public function validateUploadedBytes(string $bytes, string $declaredFilename, string $declaredMimeType): array
    {
        $len = strlen($bytes);
        if ($len === 0) {
            return ['valid' => false, 'error' => 'Uploaded file is empty.'];
        }
        if ($len > self::MAX_UPLOAD_SIZE_BYTES) {
            return ['valid' => false, 'error' => 'File size exceeds maximum permitted limit of 5MB.'];
        }

        $extRaw = pathinfo($declaredFilename, PATHINFO_EXTENSION);
        $ext = $extRaw !== '' ? '.' . strtolower($extRaw) : '';
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            return [
                'valid' => false,
                'error' => "Invalid file extension \"{$ext}\". Permitted extensions are: .jpg, .jpeg, .png, .webp, .gif, .pdf",
            ];
        }

        $cleanMime = strtolower(trim($declaredMimeType));
        if (!in_array($cleanMime, self::ALLOWED_MIME_TYPES, true)) {
            return [
                'valid' => false,
                'error' => "Disallowed MIME type \"{$cleanMime}\". Only JPEG, PNG, WEBP, GIF images and PDF documents are allowed.",
            ];
        }

        $detectedMime = null;
        if ($len >= 3 && ord($bytes[0]) === 0xff && ord($bytes[1]) === 0xd8 && ord($bytes[2]) === 0xff) {
            $detectedMime = 'image/jpeg';
        } elseif ($len >= 8 && substr($bytes, 0, 8) === "\x89PNG\r\n\x1a\n") {
            $detectedMime = 'image/png';
        } elseif ($len >= 6 && (substr($bytes, 0, 6) === 'GIF87a' || substr($bytes, 0, 6) === 'GIF89a')) {
            $detectedMime = 'image/gif';
        } elseif ($len >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            $detectedMime = 'image/webp';
        } elseif ($len >= 5 && substr($bytes, 0, 5) === '%PDF-') {
            $detectedMime = 'application/pdf';
        }

        if ($detectedMime === null) {
            return [
                'valid' => false,
                'error' => 'File content verification failed: binary signature does not match allowed image or PDF formats.',
            ];
        }

        $isMatch = match ($detectedMime) {
            'image/jpeg' => $ext === '.jpg' || $ext === '.jpeg',
            'image/png' => $ext === '.png',
            'image/gif' => $ext === '.gif',
            'image/webp' => $ext === '.webp',
            'application/pdf' => $ext === '.pdf',
            default => false,
        };

        if (!$isMatch) {
            return [
                'valid' => false,
                'error' => "File extension \"{$ext}\" does not match the actual binary content type ({$detectedMime}).",
            ];
        }

        return [
            'valid' => true,
            'safeFilename' => SecurityService::generateUuidV4() . $ext,
            'detectedMime' => $detectedMime,
        ];
    }
}
