<?php

namespace App\Services;

use App\Support\EnvLoader;
use Illuminate\Support\Facades\DB;

class DatabaseSchemaService
{
    public const ADMIN_EMAIL = 'lukajohn70@gmail.com';

    private static bool $isInitialized = false;

    public function __construct(private readonly SecurityService $security)
    {
    }

    public function getDriver(): string
    {
        $conn = (string) DB::getDefaultConnection();
        if ($conn === 'sqlite' || $conn === 'pgsql' || $conn === 'mysql' || $conn === 'mariadb') {
            return $conn === 'mariadb' ? 'mysql' : $conn;
        }
        return EnvLoader::resolveDatabaseDriver();
    }

    public function getEngineLabel(): string
    {
        return match ($this->getDriver()) {
            'pgsql' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => 'MySQL',
        };
    }

    public function getPdo(): \PDO
    {
        return DB::connection($this->getDriver())->getPdo();
    }

    public function table(string $logicalName): string
    {
        if ($this->getDriver() === 'pgsql') {
            return $logicalName;
        }
        return str_replace('.', '_', $logicalName);
    }

    public function getAdminInitialPassword(): string
    {
        return EnvLoader::getEnv('ADMIN_INITIAL_PASSWORD') ?? '12';
    }

    public function checkDatabaseConnection(): array
    {
        $driver = $this->getDriver();
        $ext = match ($driver) {
            'pgsql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite',
            default => 'pdo_mysql',
        };
        $driverInstalled = extension_loaded($ext);

        if (!$driverInstalled) {
            return [
                'connected' => false,
                'driver' => $driver,
                'engine' => $this->getEngineLabel(),
                'driverInstalled' => false,
                'error' => "PHP PDO extension ('{$ext}') is not enabled. Enable {$ext} in cPanel Select PHP Version.",
            ];
        }

        $maskedHost = $this->getMaskedTarget();

        try {
            $versionQuery = $driver === 'sqlite' ? 'SELECT sqlite_version() as version' : ($driver === 'mysql' ? 'SELECT VERSION() as version' : 'SELECT version() as version');
            $row = DB::connection($driver)->selectOne($versionQuery);
            return [
                'connected' => true,
                'driver' => $driver,
                'engine' => $this->getEngineLabel(),
                'driverInstalled' => true,
                'version' => $row->version ?? $this->getEngineLabel(),
                'sanitizedUrl' => $maskedHost,
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'driver' => $driver,
                'engine' => $this->getEngineLabel(),
                'driverInstalled' => true,
                'sanitizedUrl' => $maskedHost,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function getMaskedTarget(): string
    {
        $driver = $this->getDriver();
        $host = (string) config("database.connections.{$driver}.host", '127.0.0.1');
        $port = (string) config("database.connections.{$driver}.port", $driver === 'pgsql' ? '5432' : '3306');
        $db = (string) config("database.connections.{$driver}.database", 'gwylvxeo_manga');
        $user = (string) config("database.connections.{$driver}.username", '');

        if ($driver === 'sqlite') {
            return 'sqlite:' . $db;
        }

        return "{$driver}://{$user}:****@{$host}:{$port}/{$db}";
    }

    public function ensureDatabaseReady(bool $force = false): array
    {
        if (self::$isInitialized && !$force && !app()->environment('testing')) {
            return ['initialized' => true, 'message' => 'Already initialized in-memory'];
        }

        try {
            $driver = $this->getDriver();
            $pdo = $this->getPdo();
            $tableExists = false;

            if ($driver === 'pgsql') {
                $stmt = $pdo->query("
                    SELECT EXISTS (
                        SELECT FROM information_schema.tables
                        WHERE table_schema = 'catalog'
                        AND table_name = 'master_products'
                    ) AS exists
                ");
                $row = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : null;
                $tableExists = !empty($row['exists']) && ($row['exists'] === true || $row['exists'] === 't' || $row['exists'] === 1 || $row['exists'] === '1');
            } elseif ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='catalog_master_products'");
                $tableExists = (bool) ($stmt && $stmt->fetch(\PDO::FETCH_ASSOC));
            } else {
                $stmt = $pdo->query("SHOW TABLES LIKE 'catalog_master_products'");
                $tableExists = (bool) ($stmt && $stmt->fetch(\PDO::FETCH_NUM));
            }

            if (!$tableExists) {
                $this->applySchemaDdl($pdo, $driver);
            } elseif ($driver === 'pgsql') {
                $pdo->exec('CREATE SCHEMA IF NOT EXISTS inventory');
                $pdo->exec("CREATE TABLE IF NOT EXISTS inventory.stock_levels (
                    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                    variant_id UUID NOT NULL REFERENCES catalog.variants(id) ON DELETE CASCADE,
                    on_hand INT NOT NULL DEFAULT 25,
                    reserved INT NOT NULL DEFAULT 0,
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
                )");
            }

            $this->ensureVendorExtensionTables($pdo, $driver);

            $usersTbl = $this->table('identity.users');
            $adminStmt = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
            $adminStmt->execute([self::ADMIN_EMAIL]);
            if (!$adminStmt->fetch(\PDO::FETCH_ASSOC)) {
                $res = $this->seedAdminAndCategories($pdo);
                self::$isInitialized = true;
                return ['initialized' => $res['success'], 'message' => $res['message']];
            }

            self::$isInitialized = true;
            return ['initialized' => true, 'message' => 'Database tables verified and admin user active.'];
        } catch (\Throwable $e) {
            return ['initialized' => false, 'message' => $e->getMessage()];
        }
    }

    public function purgeDatabaseAndSeedAdmin(): array
    {
        try {
            $driver = $this->getDriver();
            $pdo = $this->getPdo();
            $this->applySchemaDdl($pdo, $driver);

            $tablesToClear = [
                'shipping.shipments',
                'orders.order_lines',
                'orders.orders',
                'inventory.stock_levels',
                'offers.offers',
                'catalog.variants',
                'catalog.master_products',
                'vendor.payouts',
                'vendor.profiles',
                'vendor.vendors',
            ];

            foreach ($tablesToClear as $logical) {
                $tbl = $this->table($logical);
                $pdo->exec("DELETE FROM {$tbl}");
            }

            $usersTbl = $this->table('identity.users');
            $delStmt = $pdo->prepare("DELETE FROM {$usersTbl} WHERE LOWER(email) != LOWER(?)");
            $delStmt->execute([self::ADMIN_EMAIL]);

            $res = $this->seedAdminAndCategories($pdo);
            self::$isInitialized = true;
            return $res;
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function seedAdminAndCategories(\PDO $pdo): array
    {
        $catTbl = $this->table('catalog.categories');
        $categories = [
            ['55555555-5555-5555-5555-555555555551', 'computing', 'Phones & Computing', 'fa-laptop'],
            ['55555555-5555-5555-5555-555555555552', 'electronics', 'Electronics & Audio', 'fa-headphones'],
            ['55555555-5555-5555-5555-555555555553', 'fashion', 'Fashion & Streetwear', 'fa-shirt'],
            ['55555555-5555-5555-5555-555555555554', 'home', 'Home & Appliances', 'fa-couch'],
            ['55555555-5555-5555-5555-555555555555', 'digital', 'Software & Digital Assets', 'fa-code'],
        ];

        $catChk = $pdo->prepare("SELECT id FROM {$catTbl} WHERE slug = ? LIMIT 1");
        $catIns = $pdo->prepare("INSERT INTO {$catTbl} (id, slug, name, icon_url) VALUES (?, ?, ?, ?)");
        foreach ($categories as $cat) {
            $catChk->execute([$cat[1]]);
            if (!$catChk->fetch(\PDO::FETCH_ASSOC)) {
                $catIns->execute($cat);
            }
        }

        $usersTbl = $this->table('identity.users');
        $adminHash = $this->security->hashPassword($this->getAdminInitialPassword());
        $chk = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $chk->execute([self::ADMIN_EMAIL]);
        $existing = $chk->fetch(\PDO::FETCH_ASSOC);

        if ($existing) {
            $up = $pdo->prepare("UPDATE {$usersTbl} SET name = 'Luka John', role = 'admin', password_hash = ?, status = 'active' WHERE id = ?");
            $up->execute([$adminHash, $existing['id']]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO {$usersTbl} (id, email, phone, name, role, password_hash, status, created_at)
                VALUES (?, ?, '+234 800 000 0000', 'Luka John', 'admin', ?, 'active', ?)
            ");
            $ins->execute([
                SecurityService::generateUuidV4(),
                self::ADMIN_EMAIL,
                $adminHash,
                gmdate('Y-m-d H:i:s'),
            ]);
        }

        return [
            'success' => true,
            'message' => 'Database purged successfully. All products and dummy details removed. Admin user lukajohn70@gmail.com active.',
        ];
    }

    private function applySchemaDdl(\PDO $pdo, string $driver): void
    {
        if ($driver === 'pgsql') {
            $this->applyPostgresDdl($pdo);
        } elseif ($driver === 'sqlite') {
            $this->applySqliteDdl($pdo);
        } else {
            $this->applyMysqlDdl($pdo);
        }

        $this->ensureVendorExtensionTables($pdo, $driver);
    }

    private function applyMysqlDdl(\PDO $pdo): void
    {
        $statements = [
            "CREATE TABLE IF NOT EXISTS identity_users (
                id CHAR(36) PRIMARY KEY,
                email VARCHAR(191) NOT NULL UNIQUE,
                phone VARCHAR(32) NULL,
                name VARCHAR(255) NULL,
                role VARCHAR(32) NOT NULL DEFAULT 'buyer',
                password_hash VARCHAR(255) NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS identity_password_resets (
                id CHAR(36) PRIMARY KEY,
                email VARCHAR(191) NOT NULL,
                token_hash VARCHAR(191) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_password_resets_token (token_hash),
                INDEX idx_password_resets_email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS identity_email_verifications (
                id CHAR(36) PRIMARY KEY,
                email VARCHAR(191) NOT NULL,
                otp_code VARCHAR(16) NOT NULL,
                verification_token VARCHAR(128) NOT NULL,
                expires_at DATETIME NOT NULL,
                verified_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_email_verifications_email (email),
                INDEX idx_email_verifications_token (verification_token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS vendor_vendors (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NULL,
                business_name VARCHAR(191) NOT NULL,
                legal_entity_type VARCHAR(64) NOT NULL DEFAULT 'LLC',
                tier VARCHAR(32) NOT NULL DEFAULT 'tier_1',
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                rating DECIMAL(3,2) NOT NULL DEFAULT 4.90,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS catalog_categories (
                id CHAR(36) PRIMARY KEY,
                slug VARCHAR(128) NOT NULL UNIQUE,
                name VARCHAR(128) NOT NULL,
                icon_url TEXT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS catalog_master_products (
                id CHAR(36) PRIMARY KEY,
                brand_name VARCHAR(128) NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT NOT NULL,
                category_id CHAR(36) NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'published',
                image_url TEXT NULL,
                gallery LONGTEXT NULL,
                rating DECIMAL(3,2) NOT NULL DEFAULT 4.90,
                reviews_count INT NOT NULL DEFAULT 100,
                attributes LONGTEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_master_products_cat (category_id),
                CONSTRAINT fk_mp_category FOREIGN KEY (category_id) REFERENCES catalog_categories(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS catalog_variants (
                id CHAR(36) PRIMARY KEY,
                master_product_id CHAR(36) NOT NULL,
                sku_canonical VARCHAR(64) NOT NULL UNIQUE,
                option_values LONGTEXT NULL,
                weight_g INT NOT NULL DEFAULT 500,
                dims_mm LONGTEXT NULL,
                CONSTRAINT fk_var_mp FOREIGN KEY (master_product_id) REFERENCES catalog_master_products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS offers_offers (
                id CHAR(36) PRIMARY KEY,
                vendor_id CHAR(36) NOT NULL,
                variant_id CHAR(36) NOT NULL,
                `condition` VARCHAR(32) NOT NULL DEFAULT 'new',
                price_minor BIGINT NOT NULL,
                compare_at_minor BIGINT NULL,
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                CONSTRAINT fk_offer_vendor FOREIGN KEY (vendor_id) REFERENCES vendor_vendors(id),
                CONSTRAINT fk_offer_variant FOREIGN KEY (variant_id) REFERENCES catalog_variants(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS inventory_stock_levels (
                id CHAR(36) PRIMARY KEY,
                variant_id CHAR(36) NOT NULL,
                on_hand INT NOT NULL DEFAULT 25,
                reserved INT NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_stock_variant FOREIGN KEY (variant_id) REFERENCES catalog_variants(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS orders_orders (
                id CHAR(36) PRIMARY KEY,
                order_number VARCHAR(64) NOT NULL UNIQUE,
                buyer_id CHAR(36) NULL,
                buyer_email VARCHAR(191) NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'confirmed',
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                totals LONGTEXT NULL,
                address_snapshot LONGTEXT NULL,
                payment_method VARCHAR(64) NOT NULL DEFAULT 'paystack',
                payment_ref VARCHAR(128) NULL,
                idempotency_key VARCHAR(128) NULL,
                placed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_orders_buyer_email (buyer_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS orders_order_lines (
                id CHAR(36) PRIMARY KEY,
                order_id CHAR(36) NOT NULL,
                product_id CHAR(36) NULL,
                product_title VARCHAR(255) NOT NULL,
                seller_name VARCHAR(255) NOT NULL,
                unit_price_minor BIGINT NOT NULL,
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                qty INT NOT NULL,
                image_url TEXT NULL,
                CONSTRAINT fk_ol_order FOREIGN KEY (order_id) REFERENCES orders_orders(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS shipping_shipments (
                id CHAR(36) PRIMARY KEY,
                order_id CHAR(36) NOT NULL,
                tracking_number VARCHAR(64) NOT NULL UNIQUE,
                carrier VARCHAR(64) NOT NULL DEFAULT 'Manga Express Fleet',
                status VARCHAR(32) NOT NULL DEFAULT 'in_transit',
                estimated_delivery DATETIME NULL,
                events LONGTEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_ship_order FOREIGN KEY (order_id) REFERENCES orders_orders(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }

    private function applySqliteDdl(\PDO $pdo): void
    {
        $statements = [
            "CREATE TABLE IF NOT EXISTS identity_users (
                id TEXT PRIMARY KEY,
                email TEXT UNIQUE NOT NULL,
                phone TEXT,
                name TEXT,
                role TEXT NOT NULL DEFAULT 'buyer',
                password_hash TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS identity_password_resets (
                id TEXT PRIMARY KEY,
                email TEXT NOT NULL,
                token_hash TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                used_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS identity_email_verifications (
                id TEXT PRIMARY KEY,
                email TEXT NOT NULL,
                otp_code TEXT NOT NULL,
                verification_token TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                verified_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS vendor_vendors (
                id TEXT PRIMARY KEY,
                user_id TEXT,
                business_name TEXT NOT NULL,
                legal_entity_type TEXT NOT NULL DEFAULT 'LLC',
                tier TEXT NOT NULL DEFAULT 'tier_1',
                status TEXT NOT NULL DEFAULT 'active',
                rating REAL NOT NULL DEFAULT 4.90,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS catalog_categories (
                id TEXT PRIMARY KEY,
                slug TEXT UNIQUE NOT NULL,
                name TEXT NOT NULL,
                icon_url TEXT
            )",
            "CREATE TABLE IF NOT EXISTS catalog_master_products (
                id TEXT PRIMARY KEY,
                brand_name TEXT,
                title TEXT NOT NULL,
                description TEXT NOT NULL,
                category_id TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'published',
                image_url TEXT,
                gallery TEXT DEFAULT '[]',
                rating REAL NOT NULL DEFAULT 4.9,
                reviews_count INTEGER NOT NULL DEFAULT 100,
                attributes TEXT DEFAULT '{}',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS catalog_variants (
                id TEXT PRIMARY KEY,
                master_product_id TEXT NOT NULL,
                sku_canonical TEXT UNIQUE NOT NULL,
                option_values TEXT DEFAULT '{}',
                weight_g INTEGER NOT NULL DEFAULT 500,
                dims_mm TEXT DEFAULT '{}'
            )",
            "CREATE TABLE IF NOT EXISTS offers_offers (
                id TEXT PRIMARY KEY,
                vendor_id TEXT NOT NULL,
                variant_id TEXT NOT NULL,
                condition TEXT NOT NULL DEFAULT 'new',
                price_minor INTEGER NOT NULL,
                compare_at_minor INTEGER,
                currency TEXT NOT NULL DEFAULT 'NGN',
                status TEXT NOT NULL DEFAULT 'active'
            )",
            "CREATE TABLE IF NOT EXISTS inventory_stock_levels (
                id TEXT PRIMARY KEY,
                variant_id TEXT NOT NULL,
                on_hand INTEGER NOT NULL DEFAULT 25,
                reserved INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS orders_orders (
                id TEXT PRIMARY KEY,
                order_number TEXT UNIQUE NOT NULL,
                buyer_id TEXT,
                buyer_email TEXT,
                status TEXT NOT NULL DEFAULT 'confirmed',
                currency TEXT NOT NULL DEFAULT 'NGN',
                totals TEXT DEFAULT '{}',
                address_snapshot TEXT DEFAULT '{}',
                payment_method TEXT NOT NULL DEFAULT 'paystack',
                payment_ref TEXT,
                idempotency_key TEXT,
                placed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS orders_order_lines (
                id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                product_id TEXT,
                product_title TEXT NOT NULL,
                seller_name TEXT NOT NULL,
                unit_price_minor INTEGER NOT NULL,
                currency TEXT NOT NULL DEFAULT 'NGN',
                qty INTEGER NOT NULL,
                image_url TEXT
            )",
            "CREATE TABLE IF NOT EXISTS shipping_shipments (
                id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                tracking_number TEXT UNIQUE NOT NULL,
                carrier TEXT NOT NULL DEFAULT 'Manga Express Fleet',
                status TEXT NOT NULL DEFAULT 'in_transit',
                estimated_delivery TEXT,
                events TEXT DEFAULT '[]',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }

    private function applyPostgresDdl(\PDO $pdo): void
    {
        $statements = [
            'CREATE SCHEMA IF NOT EXISTS identity',
            'CREATE SCHEMA IF NOT EXISTS vendor',
            'CREATE SCHEMA IF NOT EXISTS catalog',
            'CREATE SCHEMA IF NOT EXISTS offers',
            'CREATE SCHEMA IF NOT EXISTS inventory',
            'CREATE SCHEMA IF NOT EXISTS orders',
            'CREATE SCHEMA IF NOT EXISTS shipping',
            'CREATE SCHEMA IF NOT EXISTS payments',
            "CREATE TABLE IF NOT EXISTS identity.users (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                email VARCHAR(255) UNIQUE NOT NULL,
                phone VARCHAR(32),
                name VARCHAR(255),
                role VARCHAR(32) NOT NULL DEFAULT 'buyer',
                password_hash VARCHAR(255) NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            "CREATE TABLE IF NOT EXISTS identity.password_resets (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                email VARCHAR(255) NOT NULL,
                token_hash VARCHAR(255) NOT NULL,
                expires_at TIMESTAMPTZ NOT NULL,
                used_at TIMESTAMPTZ,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            'CREATE INDEX IF NOT EXISTS idx_password_resets_token ON identity.password_resets(token_hash)',
            'CREATE INDEX IF NOT EXISTS idx_password_resets_email ON identity.password_resets(email)',
            "CREATE TABLE IF NOT EXISTS identity.email_verifications (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                email VARCHAR(255) NOT NULL,
                otp_code VARCHAR(16) NOT NULL,
                verification_token VARCHAR(128) NOT NULL,
                expires_at TIMESTAMPTZ NOT NULL,
                verified_at TIMESTAMPTZ,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            'CREATE INDEX IF NOT EXISTS idx_email_verifications_email ON identity.email_verifications(email)',
            'CREATE INDEX IF NOT EXISTS idx_email_verifications_token ON identity.email_verifications(verification_token)',
            "CREATE TABLE IF NOT EXISTS vendor.vendors (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                user_id UUID,
                business_name VARCHAR(255) NOT NULL,
                legal_entity_type VARCHAR(64) NOT NULL DEFAULT 'LLC',
                tier VARCHAR(32) NOT NULL DEFAULT 'tier_1',
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                rating NUMERIC(3,2) NOT NULL DEFAULT 4.90,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            "CREATE TABLE IF NOT EXISTS catalog.categories (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                slug VARCHAR(128) UNIQUE NOT NULL,
                name VARCHAR(128) NOT NULL,
                icon_url TEXT
            )",
            "CREATE TABLE IF NOT EXISTS catalog.master_products (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                brand_name VARCHAR(128),
                title VARCHAR(255) NOT NULL,
                description TEXT NOT NULL,
                category_id UUID NOT NULL REFERENCES catalog.categories(id),
                status VARCHAR(32) NOT NULL DEFAULT 'published',
                image_url TEXT,
                gallery JSONB NOT NULL DEFAULT '[]',
                rating NUMERIC(3, 2) NOT NULL DEFAULT 4.9,
                reviews_count INT NOT NULL DEFAULT 100,
                attributes JSONB NOT NULL DEFAULT '{}',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            "CREATE TABLE IF NOT EXISTS catalog.variants (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                master_product_id UUID NOT NULL REFERENCES catalog.master_products(id) ON DELETE CASCADE,
                sku_canonical VARCHAR(64) UNIQUE NOT NULL,
                option_values JSONB NOT NULL DEFAULT '{}',
                weight_g INT NOT NULL DEFAULT 500,
                dims_mm JSONB DEFAULT '{}'
            )",
            "CREATE TABLE IF NOT EXISTS offers.offers (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                vendor_id UUID NOT NULL REFERENCES vendor.vendors(id),
                variant_id UUID NOT NULL REFERENCES catalog.variants(id),
                condition VARCHAR(32) NOT NULL DEFAULT 'new',
                price_minor BIGINT NOT NULL CHECK (price_minor > 0),
                compare_at_minor BIGINT,
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                status VARCHAR(32) NOT NULL DEFAULT 'active'
            )",
            "CREATE TABLE IF NOT EXISTS inventory.stock_levels (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                variant_id UUID NOT NULL REFERENCES catalog.variants(id) ON DELETE CASCADE,
                on_hand INT NOT NULL DEFAULT 25,
                reserved INT NOT NULL DEFAULT 0,
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            "CREATE TABLE IF NOT EXISTS orders.orders (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                order_number VARCHAR(64) UNIQUE NOT NULL,
                buyer_id UUID,
                buyer_email VARCHAR(255),
                status VARCHAR(32) NOT NULL DEFAULT 'confirmed',
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                totals JSONB NOT NULL DEFAULT '{}',
                address_snapshot JSONB NOT NULL DEFAULT '{}',
                payment_method VARCHAR(64) NOT NULL DEFAULT 'paystack',
                payment_ref VARCHAR(128),
                idempotency_key VARCHAR(128),
                placed_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
            "CREATE TABLE IF NOT EXISTS orders.order_lines (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                order_id UUID NOT NULL REFERENCES orders.orders(id) ON DELETE CASCADE,
                product_id UUID,
                product_title VARCHAR(255) NOT NULL,
                seller_name VARCHAR(255) NOT NULL,
                unit_price_minor BIGINT NOT NULL,
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                qty INT NOT NULL CHECK (qty > 0),
                image_url TEXT
            )",
            "CREATE TABLE IF NOT EXISTS shipping.shipments (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                order_id UUID NOT NULL REFERENCES orders.orders(id) ON DELETE CASCADE,
                tracking_number VARCHAR(64) UNIQUE NOT NULL,
                carrier VARCHAR(64) NOT NULL DEFAULT 'Manga Express Fleet',
                status VARCHAR(32) NOT NULL DEFAULT 'in_transit',
                estimated_delivery TIMESTAMPTZ,
                events JSONB NOT NULL DEFAULT '[]',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }

    /**
     * Ensure vendor profile & payout tables exist idempotently across existing databases.
     */
    public function ensureVendorExtensionTables(\PDO $pdo, string $driver): void
    {
        if ($driver === 'pgsql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendor.profiles (
                vendor_id UUID PRIMARY KEY REFERENCES vendor.vendors(id) ON DELETE CASCADE,
                owner_name VARCHAR(128),
                phone VARCHAR(48),
                support_email VARCHAR(191),
                city VARCHAR(64) DEFAULT 'Kaduna',
                description TEXT,
                bank_name VARCHAR(128),
                account_number VARCHAR(32),
                account_name VARCHAR(191),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendor.payouts (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                vendor_id UUID NOT NULL REFERENCES vendor.vendors(id) ON DELETE CASCADE,
                amount_minor BIGINT NOT NULL,
                currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
                bank_name VARCHAR(128) NOT NULL,
                account_number VARCHAR(32) NOT NULL,
                account_name VARCHAR(191),
                status VARCHAR(32) NOT NULL DEFAULT 'processing',
                reference VARCHAR(64) NOT NULL UNIQUE,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )");
            return;
        }

        if ($driver === 'sqlite') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_profiles (
                vendor_id TEXT PRIMARY KEY,
                owner_name TEXT,
                phone TEXT,
                support_email TEXT,
                city TEXT DEFAULT 'Kaduna',
                description TEXT,
                bank_name TEXT,
                account_number TEXT,
                account_name TEXT,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_payouts (
                id TEXT PRIMARY KEY,
                vendor_id TEXT NOT NULL,
                amount_minor INTEGER NOT NULL,
                currency TEXT NOT NULL DEFAULT 'NGN',
                bank_name TEXT NOT NULL,
                account_number TEXT NOT NULL,
                account_name TEXT,
                status TEXT NOT NULL DEFAULT 'processing',
                reference TEXT UNIQUE NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_profiles (
            vendor_id CHAR(36) PRIMARY KEY,
            owner_name VARCHAR(128) NULL,
            phone VARCHAR(48) NULL,
            support_email VARCHAR(191) NULL,
            city VARCHAR(64) NOT NULL DEFAULT 'Kaduna',
            description TEXT NULL,
            bank_name VARCHAR(128) NULL,
            account_number VARCHAR(32) NULL,
            account_name VARCHAR(191) NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_vprof_vendor FOREIGN KEY (vendor_id) REFERENCES vendor_vendors(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_payouts (
            id CHAR(36) PRIMARY KEY,
            vendor_id CHAR(36) NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency VARCHAR(3) NOT NULL DEFAULT 'NGN',
            bank_name VARCHAR(128) NOT NULL,
            account_number VARCHAR(32) NOT NULL,
            account_name VARCHAR(191) NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'processing',
            reference VARCHAR(64) NOT NULL UNIQUE,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_vpayout_vendor (vendor_id),
            CONSTRAINT fk_vpayout_vendor FOREIGN KEY (vendor_id) REFERENCES vendor_vendors(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}
