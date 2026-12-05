<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DatabaseSchemaService;
use App\Services\SecurityService;
use App\Support\EnvLoader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
                    'database' => 'PostgreSQL',
                    'driverInstalled' => $conn['driverInstalled'],
                    'connected' => false,
                    'error' => 'Database connection failed',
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

            $tables = [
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
            $pdo = DB::connection('pgsql')->getPdo();
            foreach ($tables as $table) {
                try {
                    $row = $pdo->query("SELECT COUNT(*) as count FROM {$table}")->fetch(\PDO::FETCH_ASSOC);
                    $counts[$table] = (int) ($row['count'] ?? 0);
                } catch (\Throwable) {
                    $counts[$table] = -1;
                }
            }

            $adminUserExists = false;
            try {
                $st = $pdo->prepare('SELECT email, role FROM identity.users WHERE email ILIKE ? LIMIT 1');
                $st->execute([DatabaseSchemaService::ADMIN_EMAIL]);
                $adminUserExists = (bool) $st->fetch(\PDO::FETCH_ASSOC);
            } catch (\Throwable) {
            }

            $rawUrl = EnvLoader::getRawDatabaseUrl();
            $cleanUrl = EnvLoader::sanitizeConnectionString($rawUrl);
            $maskedHost = $cleanUrl !== ''
                ? (preg_replace('/:[^:@]*@/', ':****@', $cleanUrl) ?? $cleanUrl)
                : 'configured via environment';

            return response()->json([
                'success' => true,
                'database' => 'PostgreSQL',
                'connected' => true,
                'driverInstalled' => true,
                'version' => $conn['version'] ?? null,
                'host' => $maskedHost,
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
                'success' => true,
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
