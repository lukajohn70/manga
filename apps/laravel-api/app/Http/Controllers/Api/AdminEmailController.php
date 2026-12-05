<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmailService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminEmailController extends Controller
{
    use AdminGuard;

    public function __construct(
        private readonly SecurityService $security,
        private readonly EmailService $emailService,
    ) {
    }

    public function status(Request $request): JsonResponse
    {
        try {
            if (!$this->isAuthorizedAdmin($request, $this->security)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied: Platform Administrator privileges required.',
                ], 403);
            }

            $config = $this->emailService->getEmailConfig(true);
            $verification = $this->emailService->verifySmtpConnection();

            $maskedUser = 'Not set';
            if (!empty($config['user'])) {
                $parts = explode('@', (string) $config['user'], 2);
                $maskedUser = substr($parts[0], 0, 3) . '***@' . ($parts[1] ?? '');
            }

            return response()->json([
                'success' => true,
                'service' => 'Manga Mailing System',
                'configured' => $config['isConfigured'],
                'details' => [
                    'host' => $config['host'] ?: 'Not set',
                    'port' => $config['port'],
                    'secure' => $config['secure'],
                    'user' => $maskedUser,
                    'fromName' => $config['fromName'],
                    'fromAddress' => $config['fromAddress'],
                    'mode' => $config['isConfigured']
                        ? 'Live SMTP Transport'
                        : 'Resilient Simulated Dispatch (Dev/Offline)',
                ],
                'connection' => $verification,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to inspect email service status.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function action(Request $request): JsonResponse
    {
        try {
            if (!$this->isAuthorizedAdmin($request, $this->security)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied: Platform Administrator privileges required.',
                ], 403);
            }

            if (!$this->security->verifyCsrf($request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or missing CSRF token.',
                ], 403);
            }

            $body = $request->all();
            $action = (string) ($body['action'] ?? 'test-email');
            $recipient = strtolower(trim((string) ($body['recipient'] ?? '')));

            if ($action === 'test-email') {
                if (!$this->security->validateEmail($recipient)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Please provide a valid recipient email address.',
                    ], 400);
                }

                $this->emailService->getEmailConfig(true);
                $result = $this->emailService->sendTestEmail($recipient);

                $msg = $result['success']
                    ? (!empty($result['simulated'])
                        ? "Simulated test email generated for {$recipient} (SMTP credentials not yet configured)."
                        : "Live test email dispatched successfully to {$recipient} via SMTP!")
                    : ('Failed to dispatch test email: ' . ($result['error'] ?? 'Unknown error'));

                return response()->json([
                    'success' => $result['success'],
                    'simulated' => $result['simulated'],
                    'messageId' => $result['messageId'] ?? null,
                    'message' => $msg,
                    'error' => $result['error'] ?? null,
                ]);
            }

            if ($action === 'verify') {
                $verification = $this->emailService->verifySmtpConnection();
                return response()->json([
                    'success' => $verification['connected'],
                    'verification' => $verification,
                ]);
            }

            return response()->json(['success' => false, 'message' => 'Unsupported action.'], 400);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Mailing action failed.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
