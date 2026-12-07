<?php

namespace App\Support;

class EnvLoader
{
    /**
     * Strip matched surrounding single or double quotes while preserving inner characters.
     */
    public static function stripQuotes(string $value): string
    {
        $trimmed = trim($value);
        $len = strlen($trimmed);
        if ($len >= 2) {
            $first = $trimmed[0];
            $last = $trimmed[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($trimmed, 1, -1);
            }
        }
        return $trimmed;
    }

    /**
     * Get an environment variable from $_ENV, $_SERVER, or getenv().
     */
    public static function getEnv(string $key, ?string $default = null): ?string
    {
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string) $_SERVER[$key];
        }
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        return $default;
    }

    /**
     * Scan fallback .env locations (including Truehost cPanel root) and inject missing keys.
     */
    public static function loadFallbackEnvFiles(bool $forceRefresh = false): void
    {
        $base = base_path();
        $candidates = [
            $base . '/.env',
            dirname($base) . '/.env',
            dirname($base, 2) . '/.env',
            '/home/gwylvxeo/manga.jlm.com.ng/.env',
            '/home/gwylvxeo/manga.jlm.com.ng/apps/web-store/.env',
            '/home/gwylvxeo/.env',
        ];

        foreach (array_unique($candidates) as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            $lines = @file($file, FILE_IGNORE_NEW_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                $eqPos = strpos($trimmed, '=');
                if ($eqPos === false || $eqPos === 0) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $eqPos));
                $rawVal = substr($trimmed, $eqPos + 1);
                $val = self::stripQuotes($rawVal);
                if ($val === '' || str_contains($val, 'REPLACE_WITH_SECURE_DATABASE_PASSWORD')) {
                    continue;
                }
                $existing = self::getEnv($key);
                if ($existing === null || $forceRefresh) {
                    $_ENV[$key] = $val;
                    $_SERVER[$key] = $val;
                    @putenv("{$key}={$val}");
                }
            }
        }
    }

    /**
     * Normalize database connection URL (spaces, IPv4 127.0.0.1 for cPanel localhost, '%' encoding).
     */
    public static function sanitizeConnectionString(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $str = trim($raw);
        $str = preg_replace('/\s*@\s*/', '@', $str) ?? $str;
        $str = preg_replace('/\s*:\s*/', ':', $str) ?? $str;
        $str = preg_replace('/\s*\/\s*/', '/', $str) ?? $str;
        $str = preg_replace('/@(localhost|hostname)([:\/]|$)/', '@127.0.0.1$2', $str) ?? $str;

        if (preg_match('/^((?:mysql|mariadb|postgres(?:ql)?):\/\/[^:]+:)(.+)(@[^@\/]+(?::\d+)?\/.*)$/', $str, $m)) {
            $pass = preg_replace('/%(?![0-9a-fA-F]{2})/', '%25', $m[2]) ?? $m[2];
            $str = $m[1] . $pass . $m[3];
        }

        return $str;
    }

    /**
     * Return raw database URL from environment if configured and non-placeholder.
     */
    public static function getRawDatabaseUrl(): string
    {
        $raw = self::getEnv('DATABASE_URL')
            ?? self::getEnv('MYSQL_URL')
            ?? self::getEnv('POSTGRES_URL')
            ?? self::getEnv('POSTGRES_PRISMA_URL')
            ?? self::getEnv('DB_URL')
            ?? '';

        if (str_contains($raw, 'REPLACE_WITH_SECURE_DATABASE_PASSWORD')) {
            return '';
        }

        return $raw;
    }

    /**
     * Determine active database driver ('mysql' or 'pgsql') from environment.
     */
    public static function resolveDatabaseDriver(): string
    {
        $explicit = strtolower((string) (self::getEnv('DB_CONNECTION') ?? ''));
        if ($explicit === 'mysql' || $explicit === 'mariadb') {
            return 'mysql';
        }
        if ($explicit === 'pgsql' || $explicit === 'postgres' || $explicit === 'postgresql') {
            return 'pgsql';
        }

        $rawUrl = strtolower(self::getRawDatabaseUrl());
        if (str_starts_with($rawUrl, 'mysql://') || str_starts_with($rawUrl, 'mariadb://')) {
            return 'mysql';
        }
        if (str_starts_with($rawUrl, 'postgres://') || str_starts_with($rawUrl, 'postgresql://')) {
            return 'pgsql';
        }

        if (self::getEnv('MYSQL_DATABASE') || self::getEnv('MYSQL_USER') || self::getEnv('DB_DATABASE')) {
            return 'mysql';
        }

        if (self::getEnv('POSTGRES_DB') || self::getEnv('POSTGRES_USER')) {
            return 'pgsql';
        }

        return 'mysql';
    }

    /**
     * Configure Laravel's database connection dynamically (MySQL primary, PostgreSQL optional).
     */
    public static function configureDatabase(): void
    {
        if (app()->environment('testing') || app()->runningUnitTests() || (app()->runningInConsole() && ($_SERVER['argv'][1] ?? null) === 'test')) {
            return;
        }

        self::loadFallbackEnvFiles();

        $driver = self::resolveDatabaseDriver();
        $rawUrl = self::getRawDatabaseUrl();
        $cleanUrl = self::sanitizeConnectionString($rawUrl);

        if ($driver === 'mysql') {
            self::configureMysql($cleanUrl);
            return;
        }

        self::configurePostgres($cleanUrl);
    }

    private static function configureMysql(string $cleanUrl): void
    {
        $host = self::getEnv('MYSQL_HOST') ?? self::getEnv('DB_HOST') ?? '127.0.0.1';
        $port = self::getEnv('MYSQL_PORT') ?? self::getEnv('DB_PORT') ?? '3306';
        $database = self::getEnv('MYSQL_DATABASE') ?? self::getEnv('DB_DATABASE') ?? self::getEnv('POSTGRES_DB') ?? 'gwylvxeo_manga';
        $username = self::getEnv('MYSQL_USER') ?? self::getEnv('DB_USERNAME') ?? self::getEnv('POSTGRES_USER') ?? 'gwylvxeo_manga_user';
        $password = self::getEnv('MYSQL_PASSWORD') ?? self::getEnv('DB_PASSWORD') ?? self::getEnv('POSTGRES_PASSWORD') ?? '';

        if ($cleanUrl !== '' && (str_starts_with(strtolower($cleanUrl), 'mysql://') || str_starts_with(strtolower($cleanUrl), 'mariadb://'))) {
            $parsed = @parse_url($cleanUrl);
            if (is_array($parsed) && !empty($parsed['host'])) {
                $host = str_replace('localhost', '127.0.0.1', (string) $parsed['host']);
                $port = (string) ($parsed['port'] ?? $port);
                $database = ltrim((string) ($parsed['path'] ?? $database), '/');
                $username = isset($parsed['user']) ? urldecode((string) $parsed['user']) : $username;
                $password = isset($parsed['pass']) ? urldecode((string) $parsed['pass']) : $password;
            }
        }

        $host = str_replace('localhost', '127.0.0.1', $host);

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => $host,
            'database.connections.mysql.port' => $port,
            'database.connections.mysql.database' => $database,
            'database.connections.mysql.username' => $username,
            'database.connections.mysql.password' => $password,
            'database.connections.mysql.charset' => 'utf8mb4',
            'database.connections.mysql.collation' => 'utf8mb4_unicode_ci',
            'database.connections.mysql.strict' => true,
            'database.connections.mysql.options' => extension_loaded('pdo_mysql')
                ? [\PDO::ATTR_TIMEOUT => 4]
                : [],
        ]);
    }

    private static function configurePostgres(string $cleanUrl): void
    {
        $dbSsl = self::getEnv('DATABASE_SSL');
        $pgSslMode = self::getEnv('PGSSLMODE');
        $isExplicitlyDisabled = ($dbSsl === 'false' || $pgSslMode === 'disable');
        $isExplicitlyEnabled = ($dbSsl === 'true' || $pgSslMode === 'require');

        $isCloudProvider = $cleanUrl !== '' && (
            str_contains($cleanUrl, 'supabase') ||
            str_contains($cleanUrl, 'neon.tech') ||
            str_contains($cleanUrl, 'render.com') ||
            str_contains($cleanUrl, 'railway.app') ||
            str_contains($cleanUrl, 'rds.amazonaws.com') ||
            str_contains($cleanUrl, 'sslmode=require')
        );

        $pgHost = self::getEnv('POSTGRES_HOST') ?? self::getEnv('DB_HOST') ?? '127.0.0.1';
        $isLocal = ($cleanUrl !== '' && (str_contains($cleanUrl, 'localhost') || str_contains($cleanUrl, '127.0.0.1')))
            || ($cleanUrl === '' && ($pgHost === 'localhost' || $pgHost === '127.0.0.1'));

        $useSsl = !$isExplicitlyDisabled && (
            $isExplicitlyEnabled ||
            $isCloudProvider ||
            (!$isLocal && self::getEnv('NODE_ENV') === 'production')
        );

        $sslMode = $useSsl ? 'require' : ($isExplicitlyDisabled ? 'disable' : 'prefer');

        if ($cleanUrl !== '') {
            $parsed = @parse_url($cleanUrl);
            if (is_array($parsed) && !empty($parsed['host'])) {
                $host = str_replace('localhost', '127.0.0.1', (string) $parsed['host']);
                $port = (string) ($parsed['port'] ?? '5432');
                $database = ltrim((string) ($parsed['path'] ?? 'gwylvxeo_manga'), '/');
                $username = isset($parsed['user']) ? urldecode((string) $parsed['user']) : 'gwylvxeo_manga_user';
                $password = isset($parsed['pass']) ? urldecode((string) $parsed['pass']) : '';

                config([
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.host' => $host,
                    'database.connections.pgsql.port' => $port,
                    'database.connections.pgsql.database' => $database,
                    'database.connections.pgsql.username' => $username,
                    'database.connections.pgsql.password' => $password,
                    'database.connections.pgsql.sslmode' => $sslMode,
                    'database.connections.pgsql.options' => [\PDO::ATTR_TIMEOUT => 4],
                ]);
                return;
            }
        }

        $host = str_replace('localhost', '127.0.0.1', $pgHost);
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.host' => $host,
            'database.connections.pgsql.port' => self::getEnv('POSTGRES_PORT') ?? self::getEnv('DB_PORT') ?? '5432',
            'database.connections.pgsql.database' => self::getEnv('POSTGRES_DB') ?? self::getEnv('DB_DATABASE') ?? 'gwylvxeo_manga',
            'database.connections.pgsql.username' => self::getEnv('POSTGRES_USER') ?? self::getEnv('DB_USERNAME') ?? 'gwylvxeo_manga_user',
            'database.connections.pgsql.password' => self::getEnv('POSTGRES_PASSWORD') ?? self::getEnv('DB_PASSWORD') ?? 'manga_password',
            'database.connections.pgsql.sslmode' => $sslMode,
            'database.connections.pgsql.options' => [\PDO::ATTR_TIMEOUT => 4],
        ]);
    }

    /**
     * Ensure APP_KEY is always populated even when deployed alongside a root .env without APP_KEY.
     */
    public static function ensureAppKey(): void
    {
        if (config('app.key')) {
            return;
        }

        self::loadFallbackEnvFiles();
        $envKey = self::getEnv('APP_KEY');
        if ($envKey) {
            config(['app.key' => $envKey]);
            return;
        }

        $keyFile = storage_path('app/.laravel_app_key');
        if (is_file($keyFile)) {
            $stored = trim((string) @file_get_contents($keyFile));
            if ($stored !== '') {
                config(['app.key' => $stored]);
                return;
            }
        }

        $generated = 'base64:' . base64_encode(random_bytes(32));
        @mkdir(dirname($keyFile), 0755, true);
        @file_put_contents($keyFile, $generated);
        config(['app.key' => $generated]);
    }

    /**
     * Ensure file-based cache/session defaults on shared cPanel hosting so no SQLite/DB cache table is required.
     */
    public static function configureSharedHostingDefaults(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (config('cache.default') === 'database') {
            config(['cache.default' => 'file']);
        }
        if (config('session.driver') === 'database') {
            config(['session.driver' => 'file']);
        }
    }
}
