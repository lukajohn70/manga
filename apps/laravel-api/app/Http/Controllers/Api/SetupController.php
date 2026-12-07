<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DatabaseSchemaService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SetupController extends Controller
{
    use AdminGuard;

    public function __construct(
        private readonly SecurityService $security,
        private readonly DatabaseSchemaService $schema,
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

            $force = $request->query('force') === 'true';
            $action = $request->query('action');
            $conn = $this->schema->checkDatabaseConnection();

            if (!$conn['connected']) {
                return response()->json([
                    'success' => false,
                    'database' => $conn['engine'] ?? $this->schema->getEngineLabel(),
                    'driverInstalled' => $conn['driverInstalled'],
                    'connected' => false,
                    'error' => $conn['error'] ?? 'Database connection failed',
                    'configuredTarget' => $conn['sanitizedUrl'] ?? 'not_configured',
                ]);
            }

            $purgeMessage = null;
            if ($action === 'purge' || $request->query('purge') === 'true') {
                $purgeRes = $this->schema->purgeDatabaseAndSeedAdmin();
                $purgeMessage = $purgeRes['message'];
            } else {
                $this->schema->ensureDatabaseReady($force);
            }

            $logicalTables = [
                'catalog.categories',
                'catalog.master_products',
                'catalog.variants',
                'offers.offers',
                'vendor.vendors',
                'identity.users',
                'orders.orders',
                'shipping.shipments',
            ];

            $counts = [];
            $pdo = $this->schema->getPdo();
            foreach ($logicalTables as $logical) {
                $physical = $this->schema->table($logical);
                try {
                    $row = $pdo->query("SELECT COUNT(*) as count FROM {$physical}")->fetch(\PDO::FETCH_ASSOC);
                    $counts[$logical] = (int) ($row['count'] ?? 0);
                } catch (\Throwable) {
                    $counts[$logical] = -1;
                }
            }

            $adminUserExists = false;
            try {
                $usersTbl = $this->schema->table('identity.users');
                $st = $pdo->prepare("SELECT email, role FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $st->execute([DatabaseSchemaService::ADMIN_EMAIL]);
                $adminUserExists = (bool) $st->fetch(\PDO::FETCH_ASSOC);
            } catch (\Throwable) {
            }

            return response()->json([
                'success' => true,
                'database' => $conn['engine'] ?? $this->schema->getEngineLabel(),
                'connected' => true,
                'driverInstalled' => true,
                'version' => $conn['version'] ?? null,
                'host' => $this->schema->getMaskedTarget(),
                'purgeMessage' => $purgeMessage,
                'adminEmail' => DatabaseSchemaService::ADMIN_EMAIL,
                'adminConfigured' => $adminUserExists,
                'tableCounts' => $counts,
                'ready' => true,
            ]);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'error' => 'Operations diagnostic encountered an error.',
            ], 500);
        }
    }

    public function run(Request $request): JsonResponse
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
            if (($body['action'] ?? '') === 'purge') {
                return response()->json($this->schema->purgeDatabaseAndSeedAdmin());
            }

            $result = $this->schema->ensureDatabaseReady();
            return response()->json([
                'success' => $result['initialized'] ?? true,
                'message' => $result['message'],
            ]);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Setup operation failed.',
            ], 500);
        }
    }
}
