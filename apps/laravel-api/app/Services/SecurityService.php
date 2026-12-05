<?php

namespace App\Services;

use App\Support\EnvLoader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Cookie;

class SecurityService
{
    public const SESSION_COOKIE_NAME = 'manga_session';
    public const CSRF_COOKIE_NAME = 'manga_csrf';

    private static ?string $cachedSecret = null;

    public function getServerSecret(): string
    {
        if (self::$cachedSecret !== null) {
            return self::$cachedSecret;
        }

        $sessionSecret = EnvLoader::getEnv('SESSION_SECRET');
        if ($sessionSecret) {
            return self::$cachedSecret = $sessionSecret;
        }

        $jwtSecret = EnvLoader::getEnv('JWT_SECRET');
        if ($jwtSecret && !str_contains($jwtSecret, 'REPLACE_WITH')) {
            return self::$cachedSecret = $jwtSecret;
        }

        $appKey = config('app.key');
        if (is_string($appKey) && $appKey !== '') {
            return self::$cachedSecret = str_starts_with($appKey, 'base64:')
                ? base64_decode(substr($appKey, 7)) ?: $appKey
                : $appKey;
        }

        $secretFile = storage_path('app/.manga_session_secret');
        if (is_file($secretFile)) {
            $stored = trim((string) @file_get_contents($secretFile));
            if ($stored !== '') {
                return self::$cachedSecret = $stored;
            }
        }

        $generated = bin2hex(random_bytes(32));
        @mkdir(dirname($secretFile), 0755, true);
        @file_put_contents($secretFile, $generated);

        return self::$cachedSecret = $generated;
    }

    public function isProduction(): bool
    {
        return app()->environment('production')
            || EnvLoader::getEnv('NODE_ENV') === 'production'
            || EnvLoader::getEnv('APP_ENV') === 'production';
    }

    public function makeSessionCookie(string $token, ?int $maxAge = null): Cookie
    {
        $ttl = $maxAge ?? (7 * 24 * 60 * 60);
        return cookie(
            name: self::SESSION_COOKIE_NAME,
            value: $token,
            minutes: $ttl === 0 ? -2628000 : (int) ceil($ttl / 60),
            path: '/',
            domain: null,
            secure: $this->isProduction(),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );
    }

    public function makeCsrfCookie(string $token): Cookie
    {
        return cookie(
            name: self::CSRF_COOKIE_NAME,
            value: $token,
            minutes: 7 * 24 * 60,
            path: '/',
            domain: null,
            secure: $this->isProduction(),
            httpOnly: false,
            raw: false,
            sameSite: 'lax',
        );
    }

    /**
     * Computes OWASP-compliant scrypt$SALT_HEX$KEY_HEX hash compatible with Node.js crypto.scryptSync,
     * falling back to bcrypt if ext-sodium is unavailable.
     */
    public function hashPassword(string $password): string
    {
        if ($password === '') {
            throw new \InvalidArgumentException('Password must be a non-empty string');
        }

        if (function_exists('sodium_crypto_pwhash_scryptsalsa208sha256')) {
            $salt = bin2hex(random_bytes(16)); // 32 ASCII bytes = SODIUM_CRYPTO_PWHASH_SCRYPTSALSA208SHA256_SALTBYTES
            $derived = sodium_crypto_pwhash_scryptsalsa208sha256(64, $password, $salt, 524288, 16777216);
            return 'scrypt$' . $salt . '$' . bin2hex($derived);
        }

        return password_hash($password, PASSWORD_BCRYPT);
    }

    /**
     * Verifies bcrypt/argon2, Node-compatible scrypt$salt$hex, and legacy SHA-256 hashes.
     */
    public function verifyPassword(string $password, string $storedHash): bool
    {
        if ($password === '' || $storedHash === '') {
            return false;
        }

        if (str_starts_with($storedHash, 'scrypt$')) {
            $parts = explode('$', $storedHash);
            if (count($parts) !== 3) {
                return false;
            }
            [, $salt, $expectedHex] = $parts;
            if (
                function_exists('sodium_crypto_pwhash_scryptsalsa208sha256') &&
                strlen($salt) === SODIUM_CRYPTO_PWHASH_SCRYPTSALSA208SHA256_SALTBYTES
            ) {
                try {
                    $derived = sodium_crypto_pwhash_scryptsalsa208sha256(64, $password, $salt, 524288, 16777216);
                    return hash_equals(strtolower($expectedHex), bin2hex($derived));
                } catch (\Throwable) {
                    return false;
                }
            }
            return false;
        }

        if (str_starts_with($storedHash, '$2y$') || str_starts_with($storedHash, '$2a$') || str_starts_with($storedHash, '$argon2')) {
            return password_verify($password, $storedHash);
        }

        if (preg_match('/^[a-f0-9]{64}$/i', $storedHash)) {
            $legacy = hash('sha256', $password);
            return hash_equals(strtolower($storedHash), strtolower($legacy));
        }

        return false;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string|false
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    /**
     * Creates a cryptographically signed HMAC-SHA256 session token.
     */
    public function createSessionToken(array $user): string
    {
        $secret = $this->getServerSecret();
        $iat = time();
        $exp = $iat + 7 * 24 * 60 * 60;

        $payload = [
            'userId' => (string) $user['id'],
            'email' => strtolower(trim((string) $user['email'])),
            'role' => $user['role'],
            'name' => $user['name'] ?? null,
            'iat' => $iat,
            'exp' => $exp,
        ];

        $payloadBase64 = self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = self::base64UrlEncode(hash_hmac('sha256', $payloadBase64, $secret, true));

        return "{$payloadBase64}.{$sig}";
    }

    /**
     * Validates and extracts the session payload from a signed token.
     */
    public function verifySessionToken(?string $token): ?array
    {
        if (!$token || !str_contains($token, '.')) {
            return null;
        }

        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$payloadBase64, $providedSig] = $parts;
        $secret = $this->getServerSecret();
        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', $payloadBase64, $secret, true));

        if (!hash_equals($expectedSig, $providedSig)) {
            return null;
        }

        $decoded = self::base64UrlDecode($payloadBase64);
        if ($decoded === false) {
            return null;
        }

        $payload = json_decode($decoded, true);
        if (!is_array($payload) || empty($payload['exp']) || (int) $payload['exp'] < time()) {
            return null;
        }

        return $payload;
    }

    /**
     * Extracts session from Request via HttpOnly cookie or Authorization Bearer header.
     */
    public function getSessionFromRequest(Request $request): ?array
    {
        // Note: reading raw cookie header as fallback ensures unencrypted cookies work cleanly
        $cookieVal = $request->cookies->get(self::SESSION_COOKIE_NAME);
        if (!is_string($cookieVal) || $cookieVal === '') {
            $cookieVal = $this->extractRawCookie($request, self::SESSION_COOKIE_NAME);
        }

        if ($cookieVal) {
            $session = $this->verifySessionToken(urldecode($cookieVal));
            if ($session !== null) {
                return $session;
            }
        }

        $authHeader = (string) $request->header('Authorization', '');
        if (str_starts_with($authHeader, 'Bearer ')) {
            return $this->verifySessionToken(trim(substr($authHeader, 7)));
        }

        return null;
    }

    private function extractRawCookie(Request $request, string $name): ?string
    {
        $header = (string) $request->header('Cookie', '');
        if ($header === '') {
            return null;
        }
        if (preg_match('/(?:^|;\s*)' . preg_quote($name, '/') . '=([^;]+)/', $header, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Sliding-window rate limit stored in Laravel Cache.
     */
    public function checkRateLimit(string $key, int $limit = 5, int $windowSeconds = 900): array
    {
        $cacheKey = 'rl:' . sha1($key);
        $now = time();
        $record = Cache::get($cacheKey);

        if (!is_array($record) || $now > (int) ($record['resetAt'] ?? 0)) {
            Cache::put($cacheKey, ['count' => 1, 'resetAt' => $now + $windowSeconds], $windowSeconds);
            return ['allowed' => true, 'remaining' => $limit - 1, 'retryAfterSeconds' => 0];
        }

        if ((int) $record['count'] >= $limit) {
            $retry = max(1, (int) $record['resetAt'] - $now);
            return ['allowed' => false, 'remaining' => 0, 'retryAfterSeconds' => $retry];
        }

        $record['count'] = (int) $record['count'] + 1;
        $ttl = max(1, (int) $record['resetAt'] - $now);
        Cache::put($cacheKey, $record, $ttl);

        return ['allowed' => true, 'remaining' => max(0, $limit - $record['count']), 'retryAfterSeconds' => 0];
    }

    public function resetRateLimit(string $key): void
    {
        Cache::forget('rl:' . sha1($key));
    }

    public function generateCsrfToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Validates CSRF double-submit token or same-origin header on mutating requests.
     */
    public function verifyCsrf(Request $request): bool
    {
        $method = strtoupper($request->method());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        $cookieCsrf = $request->cookies->get(self::CSRF_COOKIE_NAME)
            ?? $this->extractRawCookie($request, self::CSRF_COOKIE_NAME);
        if (is_string($cookieCsrf)) {
            $cookieCsrf = urldecode($cookieCsrf);
        }

        $headerCsrf = $request->header('x-csrf-token')
            ?? $request->header('csrf-token')
            ?? $request->header('x-xsrf-token');

        if (is_string($cookieCsrf) && $cookieCsrf !== '' && is_string($headerCsrf) && $headerCsrf !== '') {
            if (hash_equals($cookieCsrf, $headerCsrf)) {
                return true;
            }
        }

        $origin = (string) $request->header('Origin', '');
        $host = (string) $request->header('Host', '');
        if ($origin !== '' && $host !== '') {
            $parsed = @parse_url($origin);
            if (is_array($parsed) && !empty($parsed['host'])) {
                $originHost = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
                if (strcasecmp($originHost, $host) === 0) {
                    return true;
                }
            }
        }

        $authHeader = (string) $request->header('Authorization', '');
        if (str_starts_with($authHeader, 'Bearer ')) {
            return true;
        }

        return false;
    }

    public function createPasswordResetToken(): array
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + 15 * 60);
        return ['token' => $token, 'hash' => $hash, 'expiresAt' => $expiresAt];
    }

    public function hashResetToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function sanitizeString(mixed $input): string
    {
        if ($input === null || $input === '') {
            return '';
        }
        $str = (string) $input;
        $str = str_replace(
            ['&', '<', '>', '"', "'", '/'],
            ['&amp;', '&lt;', '&gt;', '&quot;', '&#x27;', '&#x2F;'],
            $str
        );
        return trim($str);
    }

    public function validateEmail(mixed $email): bool
    {
        if (!is_string($email)) {
            return false;
        }
        $clean = trim($email);
        if (strlen($clean) < 5 || strlen($clean) > 254) {
            return false;
        }
        return (bool) preg_match(
            '/^[a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/',
            $clean
        );
    }

    public function validatePasswordStrength(mixed $password): array
    {
        if (!is_string($password) || $password === '') {
            return ['valid' => false, 'reason' => 'Password is required'];
        }
        $len = strlen($password);
        if ($len < 8) {
            return ['valid' => false, 'reason' => 'Password must be at least 8 characters long'];
        }
        if ($len > 128) {
            return ['valid' => false, 'reason' => 'Password must not exceed 128 characters'];
        }
        if (!preg_match('/[a-zA-Z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return ['valid' => false, 'reason' => 'Password must contain both letters and numbers for adequate entropy'];
        }
        return ['valid' => true];
    }

    public function validatePhone(mixed $phone): bool
    {
        if (!is_string($phone)) {
            return false;
        }
        $clean = preg_replace('/[\s\-\(\)]/', '', $phone) ?? '';
        return (bool) preg_match('/^\+?[0-9]{7,16}$/', $clean);
    }

    public function getClientIp(Request $request): string
    {
        $forwarded = (string) $request->header('x-forwarded-for', '');
        if ($forwarded !== '') {
            return trim(explode(',', $forwarded)[0]);
        }
        return (string) ($request->header('x-real-ip') ?: $request->ip() ?: '127.0.0.1');
    }

    public static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
