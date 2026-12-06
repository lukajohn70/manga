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

    public function getAdminInitialPassword(): string
    {
        return EnvLoader::getEnv('ADMIN_INITIAL_PASSWORD') ?? '12';
    }

    public function checkDatabaseConnection(): array
    {
        $driverInstalled = extension_loaded('pdo_pgsql');
        if (!$driverInstalled) {
            return [
                'connected' => false,
                'driverInstalled' => false,
                'error' => "PHP PostgreSQL PDO extension ('pdo_pgsql') is not enabled. Enable pdo_pgsql in cPanel Select PHP Version.",
            ];
        }

        $rawUrl = EnvLoader::getRawDatabaseUrl();
        $cleanUrl = EnvLoader::sanitizeConnectionString($rawUrl);
        $maskedHost = $cleanUrl !== ''
            ? (preg_replace('/:[^:@]*@/', ':****@', $cleanUrl) ?? $cleanUrl)
            : 'configured via host/user/port';

        try {
            $row = DB::connection('pgsql')->selectOne('SELECT version() as version');
            return [
                'connected' => true,
                'driverInstalled' => true,
                'version' => $row->version ?? 'PostgreSQL',
                'sanitizedUrl' => $maskedHost,
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'driverInstalled' => true,
                'sanitizedUrl' => $maskedHost,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function ensureDatabaseReady(bool $force = false): array
    {
        if (self::$isInitialized && !$force) {
            return ['initialized' => true, 'message' => 'Already initialized in-memory'];
        }

        try {
            $pdo = DB::connection('pgsql')->getPdo();

            $stmt = $pdo->query("
                SELECT EXISTS (
                    SELECT FROM information_schema.tables
                    WHERE table_schema = 'catalog'
                    AND table_name = 'master_products'
                ) AS exists
            ");
            $row = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : null;
            $tableExists = !empty($row['exists']) && ($row['exists'] === true || $row['exists'] === 't' || $row['exists'] === 1 || $row['exists'] === '1');

            if (!$tableExists) {
                $this->applySchemaDdl($pdo);
            } else {
                $pdo->exec('CREATE SCHEMA IF NOT EXISTS inventory');
                $pdo->exec("CREATE TABLE IF NOT EXISTS inventory.stock_levels (
                    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                    variant_id UUID NOT NULL REFERENCES catalog.variants(id) ON DELETE CASCADE,
                    on_hand INT NOT NULL DEFAULT 25,
                    reserved INT NOT NULL DEFAULT 0,
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
                )");
            }

            $adminStmt = $pdo->prepare('SELECT id FROM identity.users WHERE email ILIKE ? LIMIT 1');
            $adminStmt->execute([self::ADMIN_EMAIL]);
            if (!$adminStmt->fetch(\PDO::FETCH_ASSOC)) {
                $res = $this->purgeDatabaseAndSeedAdmin();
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
            $pdo = DB::connection('pgsql')->getPdo();
            $this->applySchemaDdl($pdo);

            $pdo->exec('TRUNCATE TABLE shipping.shipments CASCADE;');
            $pdo->exec('TRUNCATE TABLE orders.order_lines CASCADE;');
            $pdo->exec('TRUNCATE TABLE orders.orders CASCADE;');
            $pdo->exec('TRUNCATE TABLE offers.offers CASCADE;');
            $pdo->exec('TRUNCATE TABLE catalog.variants CASCADE;');
            $pdo->exec('TRUNCATE TABLE catalog.master_products CASCADE;');
            $pdo->exec('TRUNCATE TABLE vendor.vendors CASCADE;');

            $delStmt = $pdo->prepare('DELETE FROM identity.users WHERE email != ?');
            $delStmt->execute([self::ADMIN_EMAIL]);

            $adminHash = $this->security->hashPassword($this->getAdminInitialPassword());
            $upsert = $pdo->prepare("
                INSERT INTO identity.users (email, phone, name, role, password_hash, status)
                VALUES (?, '+234 800 000 0000', 'Luka John', 'admin', ?, 'active')
                ON CONFLICT (email) DO UPDATE SET
                    name = 'Luka John',
                    role = 'admin',
                    password_hash = EXCLUDED.password_hash,
                    status = 'active'
            ");
            $upsert->execute([self::ADMIN_EMAIL, $adminHash]);

            self::$isInitialized = true;
            return [
                'success' => true,
                'message' => 'Database purged successfully. All products and dummy details removed. Admin user lukajohn70@gmail.com active.',
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function applySchemaDdl(\PDO $pdo): void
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
            "INSERT INTO catalog.categories (id, slug, name, icon_url) VALUES
                ('55555555-5555-5555-5555-555555555551', 'computing', 'Phones & Computing', 'fa-laptop'),
                ('55555555-5555-5555-5555-555555555552', 'electronics', 'Electronics & Audio', 'fa-headphones'),
                ('55555555-5555-5555-5555-555555555553', 'fashion', 'Fashion & Streetwear', 'fa-shirt'),
                ('55555555-5555-5555-5555-555555555554', 'home', 'Home & Appliances', 'fa-couch'),
                ('55555555-5555-5555-5555-555555555555', 'digital', 'Software & Digital Assets', 'fa-code')
             ON CONFLICT (slug) DO NOTHING",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }
}
