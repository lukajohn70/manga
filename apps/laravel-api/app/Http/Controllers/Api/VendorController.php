<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DatabaseSchemaService;
use App\Services\EmailService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
                    'message' => $conn['error'] ?? 'Database PDO driver is not enabled on the server.',
                ], 503);
            }
            if (!$conn['connected']) {
                return response()->json([
                    'success' => false,
                    'message' => ($conn['engine'] ?? 'Database') . ' connection unavailable. Please verify credentials in .env.',
                ], 503);
            }

            $this->schema->ensureDatabaseReady();
            $pdo = $this->schema->getPdo();
            $usersTbl = $this->schema->table('identity.users');
            $vendorsTbl = $this->schema->table('vendor.vendors');

            $userStmt = $pdo->prepare("SELECT id, role, email FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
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
                $newRole = ((string) ($existingUser['role'] ?? '') === 'admin') ? 'admin' : 'vendor_admin';
                $upStmt = $pdo->prepare("
                    UPDATE {$usersTbl}
                    SET role = ?,
                        name = COALESCE(NULLIF(name, ''), ?),
                        phone = COALESCE(NULLIF(phone, ''), ?)
                    WHERE id = ?
                ");
                $upStmt->execute([$newRole, $cleanName, $cleanPhone, $userId]);
            } else {
                $pwdCheck = $this->security->validatePasswordStrength($body['password'] ?? null);
                if (!$pwdCheck['valid']) {
                    return response()->json([
                        'success' => false,
                        'message' => $pwdCheck['reason'] ?? 'A secure password is required for merchant registration.',
                    ], 400);
                }

                $userId = SecurityService::generateUuidV4();
                $pwdHash = $this->security->hashPassword((string) $body['password']);
                $insUser = $pdo->prepare("
                    INSERT INTO {$usersTbl} (id, email, phone, name, role, password_hash, status, created_at)
                    VALUES (?, ?, ?, ?, 'vendor_admin', ?, 'active', ?)
                ");
                $insUser->execute([$userId, $cleanEmail, $cleanPhone, $cleanName, $pwdHash, gmdate('Y-m-d H:i:s')]);
            }

            $vChk = $pdo->prepare("SELECT id, business_name FROM {$vendorsTbl} WHERE user_id = ? OR LOWER(business_name) = LOWER(?) LIMIT 1");
            $vChk->execute([$userId, $cleanBusiness]);
            $existingVendor = $vChk->fetch(\PDO::FETCH_ASSOC);

            if ($existingVendor) {
                $vendorId = (string) $existingVendor['id'];
            } else {
                $vendorId = SecurityService::generateUuidV4();
                $vIns = $pdo->prepare("
                    INSERT INTO {$vendorsTbl} (id, user_id, business_name, legal_entity_type, tier, status, rating, created_at)
                    VALUES (?, ?, ?, 'Enterprise Partner', 'tier_1', 'active', 4.95, ?)
                ");
                $vIns->execute([$vendorId, $userId, $cleanBusiness, gmdate('Y-m-d H:i:s')]);
            }

            $profTbl = $this->schema->table('vendor.profiles');
            $cleanCity = $this->security->sanitizeString($body['city'] ?? 'Kaduna') ?: 'Kaduna';
            $cleanNotes = trim(strip_tags((string) ($body['notes'] ?? '')));
            $pChk = $pdo->prepare("SELECT vendor_id FROM {$profTbl} WHERE vendor_id = ? LIMIT 1");
            $pChk->execute([$vendorId]);
            if (!$pChk->fetch(\PDO::FETCH_ASSOC)) {
                $pIns = $pdo->prepare("
                    INSERT INTO {$profTbl} (vendor_id, owner_name, phone, support_email, city, description, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $pIns->execute([$vendorId, $cleanName, $cleanPhone, $cleanEmail, $cleanCity, $cleanNotes, gmdate('Y-m-d H:i:s')]);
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

    private function resolveAuthenticatedVendor(Request $request): array
    {
        $session = $this->security->getSessionFromRequest($request);
        if (!$session) {
            return ['error' => response()->json(['success' => false, 'message' => 'Authentication required.'], 401)];
        }
        if (strtoupper((string) ($session['role'] ?? '')) !== 'VENDOR') {
            return ['error' => response()->json(['success' => false, 'message' => 'Merchant partner access required.'], 403)];
        }

        $this->schema->ensureDatabaseReady();
        $pdo = $this->schema->getPdo();
        $vendorsTbl = $this->schema->table('vendor.vendors');
        $profTbl = $this->schema->table('vendor.profiles');
        $userId = (string) ($session['userId'] ?? '');

        $vStmt = $pdo->prepare("SELECT * FROM {$vendorsTbl} WHERE user_id = ? LIMIT 1");
        $vStmt->execute([$userId]);
        $vendorRow = $vStmt->fetch(\PDO::FETCH_ASSOC);

        if (!$vendorRow) {
            $vendorId = SecurityService::generateUuidV4();
            $bizName = trim((string) ($session['name'] ?? '')) !== '' ? trim((string) $session['name']) . ' Store' : 'Manga Verified Merchant';
            $vIns = $pdo->prepare("
                INSERT INTO {$vendorsTbl} (id, user_id, business_name, legal_entity_type, tier, status, rating, created_at)
                VALUES (?, ?, ?, 'Verified Partner', 'tier_1', 'active', 4.95, ?)
            ");
            $vIns->execute([$vendorId, $userId, $bizName, gmdate('Y-m-d H:i:s')]);
            $vendorRow = [
                'id' => $vendorId,
                'user_id' => $userId,
                'business_name' => $bizName,
                'tier' => 'tier_1',
                'status' => 'active',
                'rating' => 4.95,
            ];
        }

        $pStmt = $pdo->prepare("SELECT * FROM {$profTbl} WHERE vendor_id = ? LIMIT 1");
        $pStmt->execute([$vendorRow['id']]);
        $profileRow = $pStmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        return [
            'session' => $session,
            'pdo' => $pdo,
            'vendor' => $vendorRow,
            'profile' => $profileRow,
        ];
    }

    public function dashboard(Request $request): JsonResponse
    {
        try {
            $ctx = $this->resolveAuthenticatedVendor($request);
            if (!empty($ctx['error'])) {
                return $ctx['error'];
            }

            /** @var \PDO $pdo */
            $pdo = $ctx['pdo'];
            $vendor = $ctx['vendor'];
            $profile = $ctx['profile'];
            $session = $ctx['session'];
            $vendorId = (string) $vendor['id'];
            $businessName = (string) $vendor['business_name'];

            $catalog = app(\App\Services\CatalogService::class);
            $products = $catalog->getVendorProducts($vendorId);
            $productIds = array_map(fn ($p) => (string) $p['id'], $products);

            // Fetch vendor orders (matching product_id or seller_name)
            $ordersTbl = $this->schema->table('orders.orders');
            $linesTbl = $this->schema->table('orders.order_lines');
            $shipTbl = $this->schema->table('shipping.shipments');

            $orderRows = [];
            $grossSalesNgn = 0;

            if (count($productIds) > 0) {
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $oSql = "
                    SELECT DISTINCT
                        o.id, o.order_number, o.buyer_email, o.status, o.address_snapshot, o.placed_at,
                        s.status as shipment_status
                    FROM {$ordersTbl} o
                    JOIN {$linesTbl} ol ON ol.order_id = o.id
                    LEFT JOIN {$shipTbl} s ON s.order_id = o.id
                    WHERE ol.product_id IN ({$placeholders}) OR LOWER(ol.seller_name) = LOWER(?)
                    ORDER BY o.placed_at DESC
                    LIMIT 40
                ";
                $oStmt = $pdo->prepare($oSql);
                $oStmt->execute(array_merge($productIds, [$businessName]));
                $matchedOrders = $oStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } else {
                $oStmt = $pdo->prepare("
                    SELECT DISTINCT
                        o.id, o.order_number, o.buyer_email, o.status, o.address_snapshot, o.placed_at,
                        s.status as shipment_status
                    FROM {$ordersTbl} o
                    JOIN {$linesTbl} ol ON ol.order_id = o.id
                    LEFT JOIN {$shipTbl} s ON s.order_id = o.id
                    WHERE LOWER(ol.seller_name) = LOWER(?)
                    ORDER BY o.placed_at DESC
                    LIMIT 40
                ");
                $oStmt->execute([$businessName]);
                $matchedOrders = $oStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            }

            if (count($matchedOrders) > 0) {
                $orderIds = array_map(fn ($o) => (string) $o['id'], $matchedOrders);
                $oPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
                $lStmt = $pdo->prepare("
                    SELECT order_id, product_id, product_title, seller_name, unit_price_minor, qty, image_url
                    FROM {$linesTbl}
                    WHERE order_id IN ({$oPlaceholders})
                ");
                $lStmt->execute($orderIds);
                $linesByOrder = [];
                foreach ($lStmt->fetchAll(\PDO::FETCH_ASSOC) as $l) {
                    $belongsToVendor = (!empty($l['product_id']) && in_array((string) $l['product_id'], $productIds, true))
                        || strtolower((string) $l['seller_name']) === strtolower($businessName);
                    if ($belongsToVendor) {
                        $linesByOrder[(string) $l['order_id']][] = $l;
                    }
                }

                foreach ($matchedOrders as $ord) {
                    $vLines = $linesByOrder[(string) $ord['id']] ?? [];
                    if (count($vLines) === 0) {
                        continue;
                    }
                    $orderSubtotalNgn = 0;
                    $mappedLines = [];
                    foreach ($vLines as $vl) {
                        $unitNgn = (int) round(((float) $vl['unit_price_minor']) / 100);
                        $qty = max(1, (int) $vl['qty']);
                        $orderSubtotalNgn += $unitNgn * $qty;
                        $mappedLines[] = [
                            'title' => $vl['product_title'],
                            'qty' => $qty,
                            'priceNgn' => $unitNgn,
                            'image' => $vl['image_url'],
                        ];
                    }
                    $grossSalesNgn += $orderSubtotalNgn;
                    $addr = is_string($ord['address_snapshot']) ? (json_decode($ord['address_snapshot'], true) ?: []) : [];
                    $orderRows[] = [
                        'orderNumber' => $ord['order_number'],
                        'status' => $ord['status'] ?: 'confirmed',
                        'shipmentStatus' => $ord['shipment_status'] ?: 'in_transit',
                        'buyerName' => $addr['name'] ?? ($ord['buyer_email'] ?? 'Verified Customer'),
                        'buyerCity' => trim(($addr['lga'] ?? '') . ' ' . ($addr['state'] ?? 'Kaduna')),
                        'totalNgn' => $orderSubtotalNgn,
                        'placedAt' => $ord['placed_at'],
                        'items' => $mappedLines,
                    ];
                }
            }

            // Payouts ledger
            $payoutTbl = $this->schema->table('vendor.payouts');
            $pStmt = $pdo->prepare("
                SELECT id, amount_minor, currency, bank_name, account_number, account_name, status, reference, created_at
                FROM {$payoutTbl}
                WHERE vendor_id = ?
                ORDER BY created_at DESC
                LIMIT 30
            ");
            $pStmt->execute([$vendorId]);
            $payoutRows = $pStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $withdrawnNgn = 0;
            $payouts = array_map(function ($r) use (&$withdrawnNgn) {
                $amtNgn = (int) round(((float) $r['amount_minor']) / 100);
                if (($r['status'] ?? '') !== 'failed') {
                    $withdrawnNgn += $amtNgn;
                }
                return [
                    'id' => (string) $r['id'],
                    'amountNgn' => $amtNgn,
                    'currency' => $r['currency'] ?: 'NGN',
                    'bankName' => $r['bank_name'],
                    'accountNumber' => $r['account_number'],
                    'accountName' => $r['account_name'],
                    'status' => $r['status'],
                    'reference' => $r['reference'],
                    'createdAt' => $r['created_at'],
                ];
            }, $payoutRows);

            $availableBalanceNgn = max(0, $grossSalesNgn - $withdrawnNgn);
            $openOrdersCount = count(array_filter($orderRows, fn ($o) => ($o['status'] ?? '') !== 'delivered'));

            return response()->json([
                'success' => true,
                'vendor' => [
                    'id' => $vendorId,
                    'businessName' => $businessName,
                    'ownerName' => $profile['owner_name'] ?? ($session['name'] ?? ''),
                    'email' => (string) ($session['email'] ?? ''),
                    'phone' => $profile['phone'] ?? '+234 800 000 0000',
                    'supportEmail' => $profile['support_email'] ?? ($session['email'] ?? ''),
                    'city' => $profile['city'] ?? 'Kaduna',
                    'description' => $profile['description'] ?? '',
                    'bankName' => $profile['bank_name'] ?? '',
                    'accountNumber' => $profile['account_number'] ?? '',
                    'accountName' => $profile['account_name'] ?? '',
                    'tier' => $vendor['tier'] ?? 'tier_1',
                    'status' => $vendor['status'] ?? 'active',
                    'rating' => (float) ($vendor['rating'] ?? 4.95),
                ],
                'kpis' => [
                    'availableBalanceNgn' => $availableBalanceNgn,
                    'grossSalesNgn' => $grossSalesNgn,
                    'activeProductsCount' => count($products),
                    'openOrdersCount' => $openOrdersCount,
                ],
                'products' => $products,
                'orders' => $orderRows,
                'payouts' => $payouts,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load merchant dashboard.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateProfile(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
            }
            $ctx = $this->resolveAuthenticatedVendor($request);
            if (!empty($ctx['error'])) {
                return $ctx['error'];
            }

            /** @var \PDO $pdo */
            $pdo = $ctx['pdo'];
            $vendorId = (string) $ctx['vendor']['id'];
            $body = $request->all();

            $storeName = $this->security->sanitizeString($body['businessName'] ?? '');
            $ownerName = $this->security->sanitizeString($body['ownerName'] ?? '');
            $phone = $this->security->sanitizeString($body['phone'] ?? '');
            $supportEmail = strtolower(trim((string) ($body['supportEmail'] ?? '')));
            $city = $this->security->sanitizeString($body['city'] ?? 'Kaduna') ?: 'Kaduna';
            $description = trim(strip_tags((string) ($body['description'] ?? '')));
            $bankName = $this->security->sanitizeString($body['bankName'] ?? '');
            $accountNumber = preg_replace('/\D+/', '', (string) ($body['accountNumber'] ?? ''));
            $accountName = $this->security->sanitizeString($body['accountName'] ?? '');

            if (strlen($storeName) < 2) {
                return response()->json(['success' => false, 'message' => 'Store name is required.'], 400);
            }
            if ($bankName === '' || strlen((string) $accountNumber) < 10) {
                return response()->json(['success' => false, 'message' => 'Valid payout bank name and 10-digit account number are required.'], 400);
            }

            $vendorsTbl = $this->schema->table('vendor.vendors');
            $profTbl = $this->schema->table('vendor.profiles');

            $pdo->prepare("UPDATE {$vendorsTbl} SET business_name = ? WHERE id = ?")->execute([$storeName, $vendorId]);

            $chk = $pdo->prepare("SELECT vendor_id FROM {$profTbl} WHERE vendor_id = ? LIMIT 1");
            $chk->execute([$vendorId]);
            $nowSql = gmdate('Y-m-d H:i:s');

            if ($chk->fetch(\PDO::FETCH_ASSOC)) {
                $pdo->prepare("
                    UPDATE {$profTbl}
                    SET owner_name = ?, phone = ?, support_email = ?, city = ?, description = ?,
                        bank_name = ?, account_number = ?, account_name = ?, updated_at = ?
                    WHERE vendor_id = ?
                ")->execute([
                    $ownerName, $phone, $supportEmail, $city, $description,
                    $bankName, $accountNumber, $accountName, $nowSql, $vendorId,
                ]);
            } else {
                $pdo->prepare("
                    INSERT INTO {$profTbl} (vendor_id, owner_name, phone, support_email, city, description, bank_name, account_number, account_name, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $vendorId, $ownerName, $phone, $supportEmail, $city, $description,
                    $bankName, $accountNumber, $accountName, $nowSql,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Store profile and Nigerian bank payout details updated!',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save store profile.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function requestPayout(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
            }
            $ctx = $this->resolveAuthenticatedVendor($request);
            if (!empty($ctx['error'])) {
                return $ctx['error'];
            }

            $profile = $ctx['profile'];
            $bankName = trim((string) ($profile['bank_name'] ?? ''));
            $accountNumber = trim((string) ($profile['account_number'] ?? ''));
            $accountName = trim((string) ($profile['account_name'] ?? ''));

            if ($bankName === '' || $accountNumber === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Please configure your Nigerian bank payout details under Store & Payout Accounts first.',
                ], 400);
            }

            $amountNgn = (float) ($request->input('amountNgn', 0));
            if ($amountNgn <= 0) {
                return response()->json(['success' => false, 'message' => 'Withdrawal amount must be greater than ₦0.'], 400);
            }

            // Compute available balance from dashboard state
            $dashData = json_decode((string) $this->dashboard($request)->getContent(), true);
            $availableNgn = (float) ($dashData['kpis']['availableBalanceNgn'] ?? 0);
            if ($amountNgn > $availableNgn) {
                return response()->json([
                    'success' => false,
                    'message' => 'Requested amount exceeds available balance (₦' . number_format($availableNgn) . ').',
                ], 400);
            }

            /** @var \PDO $pdo */
            $pdo = $ctx['pdo'];
            $payoutTbl = $this->schema->table('vendor.payouts');
            $ref = 'PAY-' . strtoupper(bin2hex(random_bytes(4)));
            $payoutId = SecurityService::generateUuidV4();

            $pdo->prepare("
                INSERT INTO {$payoutTbl} (id, vendor_id, amount_minor, currency, bank_name, account_number, account_name, status, reference, created_at)
                VALUES (?, ?, ?, 'NGN', ?, ?, ?, 'processing', ?, ?)
            ")->execute([
                $payoutId,
                $ctx['vendor']['id'],
                (int) round($amountNgn * 100),
                $bankName,
                $accountNumber,
                $accountName !== '' ? $accountName : $ctx['vendor']['business_name'],
                $ref,
                gmdate('Y-m-d H:i:s'),
            ]);

            return response()->json([
                'success' => true,
                'reference' => $ref,
                'message' => "Payout withdrawal of ₦" . number_format($amountNgn) . " queued to {$bankName} ({$accountNumber}).",
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to initiate payout request.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateOrderStatus(Request $request, string $orderNumber): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
            }
            $ctx = $this->resolveAuthenticatedVendor($request);
            if (!empty($ctx['error'])) {
                return $ctx['error'];
            }

            $status = strtolower(trim((string) $request->input('status', '')));
            if (!in_array($status, ['confirmed', 'packing', 'ready_to_ship', 'in_transit', 'delivered'], true)) {
                return response()->json(['success' => false, 'message' => 'Invalid order fulfillment status.'], 400);
            }

            /** @var \PDO $pdo */
            $pdo = $ctx['pdo'];
            $ordersTbl = $this->schema->table('orders.orders');
            $linesTbl = $this->schema->table('orders.order_lines');
            $shipTbl = $this->schema->table('shipping.shipments');
            $cleanRef = $this->security->sanitizeString($orderNumber);

            $oStmt = $pdo->prepare("SELECT id FROM {$ordersTbl} WHERE LOWER(order_number) = LOWER(?) LIMIT 1");
            $oStmt->execute([$cleanRef]);
            $order = $oStmt->fetch(\PDO::FETCH_ASSOC);
            if (!$order) {
                return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
            }

            $catalog = app(\App\Services\CatalogService::class);
            $vendorProducts = $catalog->getVendorProducts((string) $ctx['vendor']['id']);
            $productIds = array_map(fn ($p) => (string) $p['id'], $vendorProducts);
            $businessName = (string) $ctx['vendor']['business_name'];

            if (count($productIds) > 0) {
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $ownStmt = $pdo->prepare("
                    SELECT 1 FROM {$linesTbl}
                    WHERE order_id = ? AND (product_id IN ({$placeholders}) OR LOWER(seller_name) = LOWER(?))
                    LIMIT 1
                ");
                $ownStmt->execute(array_merge([$order['id']], $productIds, [$businessName]));
            } else {
                $ownStmt = $pdo->prepare("SELECT 1 FROM {$linesTbl} WHERE order_id = ? AND LOWER(seller_name) = LOWER(?) LIMIT 1");
                $ownStmt->execute([$order['id'], $businessName]);
            }

            if (!$ownStmt->fetch(\PDO::FETCH_NUM)) {
                return response()->json(['success' => false, 'message' => 'Access denied: Order does not belong to your store.'], 403);
            }

            $pdo->prepare("UPDATE {$ordersTbl} SET status = ? WHERE id = ?")->execute([$status, $order['id']]);
            $shipStatus = match ($status) {
                'delivered' => 'delivered',
                'in_transit', 'ready_to_ship' => 'in_transit',
                default => 'processing',
            };
            $pdo->prepare("UPDATE {$shipTbl} SET status = ? WHERE order_id = ?")->execute([$shipStatus, $order['id']]);

            return response()->json([
                'success' => true,
                'message' => "Order {$cleanRef} updated to " . str_replace('_', ' ', strtoupper($status)) . '.',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update order status.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
