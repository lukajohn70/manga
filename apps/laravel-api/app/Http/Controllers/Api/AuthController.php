<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuthService;
use App\Services\OrderService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly AuthService $auth,
        private readonly OrderService $orders,
    ) {
    }

    public function session(Request $request): JsonResponse
    {
        try {
            $session = $this->security->getSessionFromRequest($request);
            if (!$session) {
                return response()->json(['authenticated' => false, 'user' => null]);
            }

            return response()->json([
                'authenticated' => true,
                'user' => [
                    'id' => $session['userId'],
                    'email' => $session['email'],
                    'role' => $session['role'],
                    'name' => $session['name'] ?? null,
                ],
            ]);
        } catch (\Throwable) {
            return response()->json(['authenticated' => false, 'error' => 'Session check failed'], 500);
        }
    }

    public function handle(Request $request): JsonResponse
    {
        try {
            $clientIp = $this->security->getClientIp($request);

            if (!$this->security->verifyCsrf($request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or missing CSRF token / cross-origin request rejected.',
                ], 403);
            }

            $body = $request->all();
            $action = (string) ($body['action'] ?? 'login');

            return match ($action) {
                'logout' => $this->logout(),
                'forgot-password' => $this->forgotPassword($body, $clientIp),
                'reset-password' => $this->resetPassword($body, $clientIp),
                'send-email-otp' => $this->sendEmailOtp($body, $clientIp),
                'verify-email-otp' => $this->verifyEmailOtp($body, $clientIp),
                'register' => $this->register($body, $clientIp),
                'admin-login' => $this->adminLogin($body, $clientIp),
                'merchant-login' => $this->merchantLogin($body, $clientIp),
                default => $this->login($body, $clientIp),
            };
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication processing error. Please try again.',
            ], 500);
        }
    }

    private function logout(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Signed out successfully.',
        ])->withCookie($this->security->makeSessionCookie('', 0));
    }

    private function forgotPassword(array $body, string $clientIp): JsonResponse
    {
        $rateCheck = $this->security->checkRateLimit("pw_reset:{$clientIp}", 3, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many password reset requests. Please try again in {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $portal = match ($body['portal'] ?? 'account') {
            'admin' => 'admin',
            'merchant' => 'merchant',
            default => 'account',
        };

        $res = $this->auth->createDbPasswordReset($body['email'] ?? null, $portal);
        $payload = [
            'success' => true,
            'message' => $res['message'],
        ];
        if (!$this->security->isProduction() && !empty($res['token'])) {
            $payload['resetToken'] = $res['token'];
        }

        return response()->json($payload);
    }

    private function resetPassword(array $body, string $clientIp): JsonResponse
    {
        $rateCheck = $this->security->checkRateLimit("pw_confirm:{$clientIp}", 5, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many attempts. Please try again in {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $res = $this->auth->resetDbUserPassword(
            $body['email'] ?? null,
            $body['token'] ?? null,
            $body['password'] ?? null
        );
        if (!$res['success']) {
            return response()->json(['success' => false, 'message' => $res['message']], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $res['message'],
            'email' => $res['email'] ?? null,
        ]);
    }

    private function sendEmailOtp(array $body, string $clientIp): JsonResponse
    {
        $rateCheck = $this->security->checkRateLimit("email_otp:{$clientIp}", 5, 10 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many verification requests. Please retry in {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $res = $this->auth->createDbEmailVerificationOtp($body['email'] ?? null);
        if (!$res['success']) {
            return response()->json(['success' => false, 'message' => $res['message']], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $res['message'],
            'token' => $res['token'],
        ]);
    }

    private function verifyEmailOtp(array $body, string $clientIp): JsonResponse
    {
        $rateCheck = $this->security->checkRateLimit("verify_otp:{$clientIp}", 10, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many verification attempts. Please retry in {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $res = $this->auth->verifyDbEmailVerificationOtp($body['email'] ?? null, $body['otp'] ?? null);
        if (!$res['success']) {
            return response()->json(['success' => false, 'message' => $res['message']], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $res['message'],
            'verificationToken' => $res['verificationToken'],
        ]);
    }

    private function register(array $body, string $clientIp): JsonResponse
    {
        $rateCheck = $this->security->checkRateLimit("register:{$clientIp}", 10, 60 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Registration rate limit reached. Please retry in {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $res = $this->auth->registerDbUser([
            'email' => $body['email'] ?? null,
            'password' => $body['password'] ?? null,
            'name' => $body['name'] ?? null,
            'phone' => $body['phone'] ?? null,
            'verificationToken' => $body['verificationToken'] ?? null,
        ]);

        if (!$res['success'] || empty($res['user'])) {
            return response()->json(['success' => false, 'message' => $res['message']], 400);
        }

        return $this->buildAuthSuccessResponse($res['user'], 'Account registered successfully.');
    }

    private function adminLogin(array $body, string $clientIp): JsonResponse
    {
        $rateKey = "admin_login:{$clientIp}";
        $rateCheck = $this->security->checkRateLimit($rateKey, 5, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many administrative login attempts. Locked for {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $authRes = $this->auth->authenticateDbUser($body['email'] ?? null, $body['password'] ?? null);
        if (!$authRes['success'] || empty($authRes['user'])) {
            return response()->json([
                'success' => false,
                'message' => $authRes['message'] ?? 'Invalid administrator credentials.',
            ], 401);
        }

        if ($authRes['user']['role'] !== 'ADMIN') {
            return response()->json([
                'success' => false,
                'message' => 'Access denied: Administrator privileges required.',
            ], 403);
        }

        $this->security->resetRateLimit($rateKey);
        return $this->buildAuthSuccessResponse($authRes['user'], 'Administrator authentication verified.');
    }

    private function merchantLogin(array $body, string $clientIp): JsonResponse
    {
        $loginEmail = strtolower(trim((string) ($body['email'] ?? '')));
        $rateKey = "merchant_login:{$clientIp}:{$loginEmail}";
        $rateCheck = $this->security->checkRateLimit($rateKey, 5, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many merchant login attempts. Account temporarily locked for {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $authRes = $this->auth->authenticateDbUser($loginEmail, $body['password'] ?? null);
        if (!$authRes['success'] || empty($authRes['user'])) {
            return response()->json([
                'success' => false,
                'message' => $authRes['message'] ?? 'Authentication failed. Please check credentials.',
            ], 401);
        }

        if (($authRes['user']['role'] ?? '') !== 'VENDOR') {
            $roleLabel = ($authRes['user']['role'] ?? '') === 'ADMIN' ? 'an Administrator' : 'a customer/buyer';
            $targetMsg = ($authRes['user']['role'] ?? '') === 'ADMIN'
                ? 'Please sign in at the Admin Operations Console (/admin/login).'
                : 'Please sign in via the buyer portal or register your store to become a merchant partner.';
            return response()->json([
                'success' => false,
                'message' => "Access restricted: This account is registered as {$roleLabel}. {$targetMsg}",
                'roleMismatch' => true,
            ], 403);
        }

        $this->security->resetRateLimit($rateKey);
        return $this->buildAuthSuccessResponse(
            $authRes['user'],
            "Welcome back to your merchant console, {$authRes['user']['name']}!"
        );
    }

    private function login(array $body, string $clientIp): JsonResponse
    {
        $loginEmail = strtolower(trim((string) ($body['email'] ?? '')));
        $rateKey = "login:{$clientIp}:{$loginEmail}";
        $rateCheck = $this->security->checkRateLimit($rateKey, 5, 15 * 60);
        if (!$rateCheck['allowed']) {
            return $this->rateLimitResponse(
                "Too many failed login attempts. Account temporarily locked for {$rateCheck['retryAfterSeconds']} seconds.",
                $rateCheck['retryAfterSeconds']
            );
        }

        $authRes = $this->auth->authenticateDbUser($loginEmail, $body['password'] ?? null);
        if (!$authRes['success'] || empty($authRes['user'])) {
            return response()->json([
                'success' => false,
                'message' => $authRes['message'] ?? 'Authentication failed. Please check credentials.',
            ], 401);
        }

        if (($authRes['user']['role'] ?? '') !== 'BUYER') {
            $portalHint = ($authRes['user']['role'] ?? '') === 'ADMIN'
                ? 'Admin Console (/admin/login)'
                : 'Merchant Portal (/merchant/login)';
            return response()->json([
                'success' => false,
                'message' => "Please use your designated sign-in portal: {$portalHint}.",
                'roleMismatch' => true,
            ], 403);
        }

        $this->security->resetRateLimit($rateKey);
        $userOrders = $this->orders->getDbOrdersByEmail($authRes['user']['email']);

        return $this->buildAuthSuccessResponse(
            $authRes['user'],
            "Authentication successful. Welcome, {$authRes['user']['name']}!",
            ['orders' => $userOrders]
        );
    }

    private function buildAuthSuccessResponse(array $user, string $message, array $extra = []): JsonResponse
    {
        $sessionToken = $this->security->createSessionToken($user);
        $csrfToken = $this->security->generateCsrfToken();

        $body = array_merge([
            'success' => true,
            'user' => $user,
            'token' => $sessionToken,
            'csrfToken' => $csrfToken,
            'message' => $message,
        ], $extra);

        return response()->json($body)
            ->withCookie($this->security->makeSessionCookie($sessionToken))
            ->withCookie($this->security->makeCsrfCookie($csrfToken));
    }

    private function rateLimitResponse(string $message, int $retryAfter): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], 429, ['Retry-After' => (string) $retryAfter]);
    }
}
