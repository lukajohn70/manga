<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SecurityService;
use App\Services\UploadSecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UploadController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly UploadSecurityService $uploadSecurity,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or missing CSRF token / cross-origin request rejected.',
                ], 403);
            }

            $file = $request->file('file');
            if (!$file || !$file->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No file provided in form-data payload.',
                ], 400);
            }

            $bytes = (string) @file_get_contents($file->getRealPath());
            $declaredName = $file->getClientOriginalName() ?: 'unnamed.bin';
            $declaredMime = $file->getClientMimeType() ?: 'application/octet-stream';

            $check = $this->uploadSecurity->validateUploadedBytes($bytes, $declaredName, $declaredMime);
            if (!$check['valid']) {
                $isSizeErr = str_contains((string) ($check['error'] ?? ''), 'exceeds maximum');
                return response()->json([
                    'success' => false,
                    'message' => $check['error'],
                ], $isSizeErr ? 413 : 400);
            }

            $uploadRoot = app()->environment('testing')
                ? storage_path('framework/testing/uploads')
                : (is_dir(dirname(base_path()) . '/images') || is_file(dirname(base_path()) . '/index.html')
                    ? dirname(base_path()) . '/uploads'
                    : public_path('uploads'));

            if (!is_dir($uploadRoot)) {
                @mkdir($uploadRoot, 0755, true);
            }
            $destPath = $uploadRoot . '/' . $check['safeFilename'];
            if (@file_put_contents($destPath, $bytes) === false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to save uploaded file on server.',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'safeFilename' => $check['safeFilename'],
                'url' => '/uploads/' . $check['safeFilename'],
                'mimeType' => $check['detectedMime'],
                'sizeBytes' => strlen($bytes),
                'message' => 'File verified successfully and accepted.',
            ]);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to process file upload.',
            ], 500);
        }
    }
}
