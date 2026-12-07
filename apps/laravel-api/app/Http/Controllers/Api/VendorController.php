<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DatabaseSchemaService;
use App\Services\EmailService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly DatabaseSchemaService $schema,
        private readonly EmailService $emailService,
    ) {
    }

    public function register(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or missing CSRF token / cross-origin request rejected.',
                ], 403);
            }

            $session = $this->security->getSessionFromRequest($request);
            $body = $request->all();

            $cleanBusiness = $this->security->sanitizeString($body['businessName'] ?? '');
            if (strlen($cleanBusiness) < 2 || strlen($cleanBusiness) > 100) {
                return response()->json([
                    'success' => false,
                    'message' => 'Store Name must be between 2 and 100 characters.',
                ], 400);
            }

            $cleanName = $this->security->sanitizeString($body['ownerName'] ?? '');
            if (strlen($cleanName) < 2 || strlen($cleanName) > 100) {
                return response()->json([
                    'success' => false,
                    'message' => 'Contact Person name must be between 2 and 100 characters.',
                ], 400);
            }

            $cleanEmail = strtolower(trim((string) ($body['email'] ?? '')));
            if (!$this->security->validateEmail($cleanEmail)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide a valid business email address.',
                ], 400);
            }

            $cleanPhone = $this->security->sanitizeString($body['phone'] ?? '+234 800 000 0000');
            if (!$this->security->validatePhone($cleanPhone)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide a valid telephone number.',
                ], 400);
            }

            $conn = $this->schema->checkDatabaseConnection();
            if (!$conn['driverInstalled']) {
                return response()->json([
                    'success' => false,
                    'message' => 'PostgreSQL PDO driver (pdo_pgsql) is not enabled in PHP. Enable pdo_pgsql in cPanel Select PHP Version.',
                ], 503);
            }
            if (!$conn['connected']) {
                return response()->json([
                    'success' => false,
                    'message' => 'PostgreSQL database is currently unreachable. Please verify database credentials in .env.',
                ], 503);
            }

            $this->schema->ensureDatabaseReady();
            $pdo = DB::connection('pgsql')->getPdo();

            $userStmt = $pdo->prepare('SELECT id, role, email FROM identity.users WHERE email ILIKE ? LIMIT 1');
            $userStmt->execute([$cleanEmail]);
            $existingUser = $userStmt->fetch(\PDO::FETCH_ASSOC);

            if ($existingUser) {
                if (!$session || strtolower((string) ($session['email'] ?? '')) !== strtolower((string) $existingUser['email'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'An account with this email already exists. Please log in first to register your merchant store.',
                    ], 401);
                }

                $userId = (string) $existingUser['id'];
                $upStmt = $pdo->prepare("
                    UPDATE identity.users
                    SET role = CASE WHEN role = 'admin' THEN 'admin' ELSE 'vendor_admin' END,
                        name = COALESCE(NULLIF(name, ''), ?),
                        phone = COALESCE(NULLIF(phone, ''), ?)
                    WHERE id = ?
                ");
                $upStmt->execute([$cleanName, $cleanPhone, $userId]);
            } else {
                $pwdCheck = $this->security->validatePasswordStrength($body['password'] ?? null);
                if (!$pwdCheck['valid']) {
                    return response()->json([
                        'success' => false,
                        'message' => $pwdCheck['reason'] ?? 'A secure password is required for merchant registration.',
                    ], 400);
                }

                $pwdHash = $this->security->hashPassword((string) $body['password']);
                $insUser = $pdo->prepare("
                    INSERT INTO identity.users (email, phone, name, role, password_hash, status)
                    VALUES (?, ?, ?, 'vendor_admin', ?, 'active')
                    RETURNING id
                ");
                $insUser->execute([$cleanEmail, $cleanPhone, $cleanName, $pwdHash]);
                $row = $insUser->fetch(\PDO::FETCH_ASSOC);
                $userId = (string) ($row['id'] ?? SecurityService::generateUuidV4());
            }

            $vChk = $pdo->prepare('SELECT id, business_name FROM vendor.vendors WHERE user_id = ? OR business_name ILIKE ? LIMIT 1');
            $vChk->execute([$userId, $cleanBusiness]);
            $existingVendor = $vChk->fetch(\PDO::FETCH_ASSOC);

            if ($existingVendor) {
                $vendorId = (string) $existingVendor['id'];
            } else {
                $vIns = $pdo->prepare("
                    INSERT INTO vendor.vendors (user_id, business_name, legal_entity_type, tier, status, rating)
                    VALUES (?, ?, 'Enterprise Partner', 'tier_1', 'active', 4.95)
                    RETURNING id
                ");
                $vIns->execute([$userId, $cleanBusiness]);
                $vRow = $vIns->fetch(\PDO::FETCH_ASSOC);
                $vendorId = (string) ($vRow['id'] ?? ('ven-' . base_convert((string) time(), 10, 36)));
            }

            try {
                $this->emailService->sendMerchantWelcomeEmail([
                    'businessName' => $cleanBusiness,
                    'ownerName' => $cleanName,
                    'email' => $cleanEmail,
                ]);
            } catch (\Throwable) {
            }

            return response()->json([
                'success' => true,
                'vendorId' => $vendorId,
                'businessName' => $cleanBusiness,
                'message' => "Welcome aboard, {$cleanBusiness}! Your merchant partner store is registered and verified.",
            ]);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to process vendor registration. Please try again.',
            ], 500);
        }
    }
}
