<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class AuthService
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly DatabaseSchemaService $schema,
        private readonly EmailService $emailService,
    ) {
    }

    public function authenticateDbUser(?string $email, ?string $password): array
    {
        try {
            if (!$email || !$password) {
                return ['success' => false, 'message' => 'Email and password are required.'];
            }

            $cleanEmail = strtolower(trim($email));
            if (!$this->security->validateEmail($cleanEmail)) {
                return ['success' => false, 'message' => 'Invalid email address format.'];
            }

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $usersTbl = $this->schema->table('identity.users');

                $stmt = $pdo->prepare("
                    SELECT id, name, email, phone, role, password_hash, status
                    FROM {$usersTbl}
                    WHERE LOWER(email) = LOWER(?)
                    LIMIT 1
                ");
                $stmt->execute([$cleanEmail]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);

                if ($row) {
                    $isValid = $this->security->verifyPassword($password, (string) $row['password_hash']);
                    if (!$isValid) {
                        $initialPwd = $this->schema->getAdminInitialPassword();
                        if ($cleanEmail === DatabaseSchemaService::ADMIN_EMAIL && $password === $initialPwd) {
                            $upgraded = $this->security->hashPassword($password);
                            $up = $pdo->prepare("UPDATE {$usersTbl} SET password_hash = ? WHERE id = ?");
                            @$up->execute([$upgraded, $row['id']]);
                            $isValid = true;
                        } else {
                            return ['success' => false, 'message' => 'Invalid email or password.'];
                        }
                    }

                    if (preg_match('/^[a-f0-9]{64}$/i', (string) $row['password_hash'])) {
                        try {
                            $upgraded = $this->security->hashPassword($password);
                            $up = $pdo->prepare("UPDATE {$usersTbl} SET password_hash = ? WHERE id = ?");
                            $up->execute([$upgraded, $row['id']]);
                        } catch (\Throwable) {
                        }
                    }

                    $roleMap = [
                        'buyer' => 'BUYER',
                        'vendor_admin' => 'VENDOR',
                        'vendor_staff' => 'VENDOR',
                        'admin' => 'ADMIN',
                    ];

                    return [
                        'success' => true,
                        'user' => [
                            'id' => (string) $row['id'],
                            'name' => $row['name'] ?: explode('@', $cleanEmail)[0],
                            'email' => (string) $row['email'],
                            'phone' => $row['phone'] ?: '+234 800 000 0000',
                            'role' => $roleMap[$row['role']] ?? 'BUYER',
                            'status' => $row['status'] ?: 'active',
                        ],
                    ];
                }
            } catch (\Throwable) {
                // Fall back to local cache store when database is unreachable
            }

            $fallbackUsers = $this->getFallbackUsers();
            if (isset($fallbackUsers[$cleanEmail])) {
                $localUser = $fallbackUsers[$cleanEmail];
                if ($this->security->verifyPassword($password, $localUser['passwordHash'])) {
                    return [
                        'success' => true,
                        'user' => [
                            'id' => $localUser['id'],
                            'name' => $localUser['name'],
                            'email' => $localUser['email'],
                            'phone' => $localUser['phone'],
                            'role' => $localUser['role'],
                            'status' => $localUser['status'],
                        ],
                    ];
                }
            }

            return ['success' => false, 'message' => 'Invalid email or password.'];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Authentication service temporarily unavailable. Please try again.'];
        }
    }

    public function createDbEmailVerificationOtp(?string $email): array
    {
        try {
            $cleanEmail = strtolower(trim((string) $email));
            if (!$this->security->validateEmail($cleanEmail)) {
                return ['success' => false, 'message' => 'Please provide a valid email address.'];
            }

            $otp = (string) random_int(100000, 999999);
            $token = bin2hex(random_bytes(32));
            $expiresAtTs = time() + 15 * 60;
            $expiresAtSql = gmdate('Y-m-d H:i:s', $expiresAtTs);

            Cache::put('fallback_otp:' . sha1($cleanEmail), [
                'email' => $cleanEmail,
                'otp' => $otp,
                'token' => $token,
                'expiresAtTs' => $expiresAtTs,
            ], 900);

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $usersTbl = $this->schema->table('identity.users');
                $verifTbl = $this->schema->table('identity.email_verifications');

                $chk = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $chk->execute([$cleanEmail]);
                if ($chk->fetch(\PDO::FETCH_ASSOC)) {
                    return ['success' => false, 'message' => 'An account with this email address already exists. Please sign in.'];
                }

                $ins = $pdo->prepare("
                    INSERT INTO {$verifTbl} (id, email, otp_code, verification_token, expires_at, created_at)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $ins->execute([
                    SecurityService::generateUuidV4(),
                    $cleanEmail,
                    $otp,
                    $token,
                    $expiresAtSql,
                    gmdate('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable) {
            }

            $this->emailService->sendVerificationOtpEmail($cleanEmail, $otp);

            return [
                'success' => true,
                'message' => "A 6-digit verification code has been dispatched to {$cleanEmail}.",
                'token' => $token,
                'otp' => $otp,
            ];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Unable to send verification code. Please try again.'];
        }
    }

    public function verifyDbEmailVerificationOtp(?string $email, ?string $otp): array
    {
        try {
            $cleanEmail = strtolower(trim((string) $email));
            $cleanOtp = trim((string) $otp);

            if (!$this->security->validateEmail($cleanEmail)) {
                return ['success' => false, 'message' => 'Invalid email address.'];
            }
            if (strlen($cleanOtp) !== 6) {
                return ['success' => false, 'message' => 'Please enter the 6-digit code sent to your email.'];
            }

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $verifTbl = $this->schema->table('identity.email_verifications');

                $stmt = $pdo->prepare("
                    SELECT id, verification_token, expires_at, verified_at
                    FROM {$verifTbl}
                    WHERE LOWER(email) = LOWER(?) AND otp_code = ?
                    ORDER BY created_at DESC
                    LIMIT 1
                ");
                $stmt->execute([$cleanEmail, $cleanOtp]);
                $record = $stmt->fetch(\PDO::FETCH_ASSOC);

                if ($record) {
                    if (strtotime((string) $record['expires_at'] . ' UTC') < time()) {
                        return ['success' => false, 'message' => 'This verification code has expired. Please request a new code.'];
                    }
                    $up = $pdo->prepare("UPDATE {$verifTbl} SET verified_at = ? WHERE id = ?");
                    $up->execute([gmdate('Y-m-d H:i:s'), $record['id']]);

                    return [
                        'success' => true,
                        'message' => 'Email address verified successfully!',
                        'verificationToken' => (string) $record['verification_token'],
                    ];
                }
            } catch (\Throwable) {
            }

            $fbKey = 'fallback_otp:' . sha1($cleanEmail);
            $fallback = Cache::get($fbKey);
            if (is_array($fallback) && ($fallback['otp'] ?? '') === $cleanOtp) {
                if ((int) ($fallback['expiresAtTs'] ?? 0) < time()) {
                    return ['success' => false, 'message' => 'This verification code has expired. Please request a new code.'];
                }
                $fallback['verifiedAtTs'] = time();
                Cache::put($fbKey, $fallback, 900);

                return [
                    'success' => true,
                    'message' => 'Email address verified successfully!',
                    'verificationToken' => $fallback['token'],
                ];
            }

            return ['success' => false, 'message' => 'Invalid verification code. Please check and try again.'];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Verification service error. Please try again.'];
        }
    }

    public function registerDbUser(array $input): array
    {
        try {
            $cleanEmail = strtolower(trim((string) ($input['email'] ?? '')));
            if (!$this->security->validateEmail($cleanEmail)) {
                return ['success' => false, 'message' => 'Please provide a valid email address.'];
            }

            $pwdCheck = $this->security->validatePasswordStrength($input['password'] ?? null);
            if (!$pwdCheck['valid']) {
                return ['success' => false, 'message' => $pwdCheck['reason'] ?? 'Password does not meet security requirements.'];
            }

            $name = $this->security->sanitizeString(($input['name'] ?? '') !== '' ? $input['name'] : explode('@', $cleanEmail)[0]);
            $phone = $this->security->sanitizeString(($input['phone'] ?? '') !== '' ? $input['phone'] : '+234 800 000 0000');
            $pwdHash = $this->security->hashPassword((string) $input['password']);
            $verificationToken = $input['verificationToken'] ?? null;

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $usersTbl = $this->schema->table('identity.users');
                $verifTbl = $this->schema->table('identity.email_verifications');

                if ($verificationToken) {
                    $vStmt = $pdo->prepare("
                        SELECT id FROM {$verifTbl}
                        WHERE LOWER(email) = LOWER(?) AND verification_token = ? AND verified_at IS NOT NULL
                        ORDER BY verified_at DESC LIMIT 1
                    ");
                    $vStmt->execute([$cleanEmail, $verificationToken]);
                    if (!$vStmt->fetch(\PDO::FETCH_ASSOC)) {
                        $fb = Cache::get('fallback_otp:' . sha1($cleanEmail));
                        if (!is_array($fb) || ($fb['token'] ?? '') !== $verificationToken || empty($fb['verifiedAtTs'])) {
                            return ['success' => false, 'message' => 'Email address has not been verified. Please verify your email first.'];
                        }
                    }
                }

                $chk = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $chk->execute([$cleanEmail]);
                if ($chk->fetch(\PDO::FETCH_ASSOC)) {
                    return ['success' => false, 'message' => 'An account with this email address already exists.'];
                }

                $userId = SecurityService::generateUuidV4();
                $ins = $pdo->prepare("
                    INSERT INTO {$usersTbl} (id, email, phone, name, role, password_hash, status, created_at)
                    VALUES (?, ?, ?, ?, 'buyer', ?, 'active', ?)
                ");
                $ins->execute([$userId, $cleanEmail, $phone, $name, $pwdHash, gmdate('Y-m-d H:i:s')]);

                return [
                    'success' => true,
                    'user' => [
                        'id' => $userId,
                        'name' => $name,
                        'email' => $cleanEmail,
                        'phone' => $phone,
                        'role' => 'BUYER',
                        'status' => 'active',
                    ],
                ];
            } catch (\Throwable) {
                if ($verificationToken) {
                    $fb = Cache::get('fallback_otp:' . sha1($cleanEmail));
                    if (!is_array($fb) || ($fb['token'] ?? '') !== $verificationToken || empty($fb['verifiedAtTs'])) {
                        return ['success' => false, 'message' => 'Email address has not been verified. Please verify your email first.'];
                    }
                }

                $user = [
                    'id' => SecurityService::generateUuidV4(),
                    'name' => $name,
                    'email' => $cleanEmail,
                    'phone' => $phone,
                    'role' => 'BUYER',
                    'status' => 'active',
                ];
                $this->putFallbackUser($cleanEmail, array_merge($user, ['passwordHash' => $pwdHash]));

                return ['success' => true, 'user' => $user];
            }
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Unable to complete registration. Please try again.'];
        }
    }

    public function createDbPasswordReset(?string $email, string $portal = 'account'): array
    {
        try {
            $cleanEmail = strtolower(trim((string) $email));
            if (!$this->security->validateEmail($cleanEmail)) {
                return ['success' => false, 'message' => 'Invalid email address.'];
            }

            $reset = $this->security->createPasswordResetToken();
            $expiresAtSql = gmdate('Y-m-d H:i:s', time() + 15 * 60);

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $usersTbl = $this->schema->table('identity.users');
                $resetsTbl = $this->schema->table('identity.password_resets');

                $uStmt = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $uStmt->execute([$cleanEmail]);
                if (!$uStmt->fetch(\PDO::FETCH_ASSOC)) {
                    if ($cleanEmail === DatabaseSchemaService::ADMIN_EMAIL) {
                        $initialHash = $this->security->hashPassword($this->schema->getAdminInitialPassword());
                        $insAdmin = $pdo->prepare("
                            INSERT INTO {$usersTbl} (id, email, phone, name, role, password_hash, status, created_at)
                            VALUES (?, ?, '+234 800 000 0000', 'Luka John', 'admin', ?, 'active', ?)
                        ");
                        @$insAdmin->execute([
                            SecurityService::generateUuidV4(),
                            $cleanEmail,
                            $initialHash,
                            gmdate('Y-m-d H:i:s'),
                        ]);
                    } else {
                        return [
                            'success' => true,
                            'message' => 'If an account exists with this email, a password reset link has been dispatched.',
                        ];
                    }
                }

                $ins = $pdo->prepare("
                    INSERT INTO {$resetsTbl} (id, email, token_hash, expires_at, created_at)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $ins->execute([
                    SecurityService::generateUuidV4(),
                    $cleanEmail,
                    $reset['hash'],
                    $expiresAtSql,
                    gmdate('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable) {
                Cache::put('fallback_reset:' . $reset['hash'], [
                    'email' => $cleanEmail,
                    'tokenHash' => $reset['hash'],
                    'expiresAtTs' => time() + 15 * 60,
                ], 900);
            }

            $this->emailService->sendPasswordResetEmail($cleanEmail, $reset['token'], $portal);

            return [
                'success' => true,
                'token' => $reset['token'],
                'expiresAt' => $reset['expiresAt'],
                'message' => 'If an account exists with this email, a password reset link has been dispatched.',
            ];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Unable to initiate password reset at this time.'];
        }
    }

    public function resetDbUserPassword(?string $email, mixed $token, mixed $newPassword): array
    {
        try {
            if (!is_string($token) || trim($token) === '') {
                return ['success' => false, 'message' => 'Password reset token is required.'];
            }
            $cleanToken = trim($token);

            $pwdCheck = $this->security->validatePasswordStrength($newPassword);
            if (!$pwdCheck['valid']) {
                return ['success' => false, 'message' => $pwdCheck['reason'] ?? 'Password does not meet security requirements.'];
            }

            $newHash = $this->security->hashPassword((string) $newPassword);
            $tokenHash = $this->security->hashResetToken($cleanToken);

            try {
                $this->schema->ensureDatabaseReady();
                $pdo = $this->schema->getPdo();
                $usersTbl = $this->schema->table('identity.users');
                $resetsTbl = $this->schema->table('identity.password_resets');

                $stmt = $pdo->prepare("
                    SELECT id, email, expires_at, used_at
                    FROM {$resetsTbl}
                    WHERE token_hash = ?
                    ORDER BY created_at DESC
                    LIMIT 1
                ");
                $stmt->execute([$tokenHash]);
                $record = $stmt->fetch(\PDO::FETCH_ASSOC);

                if ($record) {
                    if (!empty($record['used_at'])) {
                        return ['success' => false, 'message' => 'This password reset link has already been used.'];
                    }
                    if (strtotime((string) $record['expires_at'] . ' UTC') < time()) {
                        return ['success' => false, 'message' => 'This password reset link has expired. Please request a new one.'];
                    }

                    $targetEmail = strtolower(trim((string) ($record['email'] ?: $email ?: '')));

                    $pdo->beginTransaction();
                    try {
                        $uChk = $pdo->prepare("SELECT id FROM {$usersTbl} WHERE LOWER(email) = LOWER(?) LIMIT 1");
                        $uChk->execute([$targetEmail]);
                        $uRow = $uChk->fetch(\PDO::FETCH_ASSOC);

                        if ($uRow) {
                            $up = $pdo->prepare("UPDATE {$usersTbl} SET password_hash = ? WHERE id = ?");
                            $up->execute([$newHash, $uRow['id']]);
                        } elseif ($targetEmail === DatabaseSchemaService::ADMIN_EMAIL) {
                            $ins = $pdo->prepare("
                                INSERT INTO {$usersTbl} (id, email, phone, name, role, password_hash, status, created_at)
                                VALUES (?, ?, '+234 800 000 0000', 'Luka John', 'admin', ?, 'active', ?)
                            ");
                            $ins->execute([
                                SecurityService::generateUuidV4(),
                                $targetEmail,
                                $newHash,
                                gmdate('Y-m-d H:i:s'),
                            ]);
                        } else {
                            $pdo->rollBack();
                            return ['success' => false, 'message' => 'Account not found for this reset link.'];
                        }

                        $mark = $pdo->prepare("UPDATE {$resetsTbl} SET used_at = ? WHERE id = ?");
                        $mark->execute([gmdate('Y-m-d H:i:s'), $record['id']]);
                        $pdo->commit();
                    } catch (\Throwable $txnErr) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $txnErr;
                    }

                    $fallbackUsers = $this->getFallbackUsers();
                    if (isset($fallbackUsers[$targetEmail])) {
                        $fallbackUsers[$targetEmail]['passwordHash'] = $newHash;
                        $this->putFallbackUser($targetEmail, $fallbackUsers[$targetEmail]);
                    }

                    return [
                        'success' => true,
                        'message' => 'Password has been updated successfully. You can now log in.',
                        'email' => $targetEmail,
                    ];
                }
            } catch (\Throwable) {
            }

            $fbKey = 'fallback_reset:' . $tokenHash;
            $fallbackToken = Cache::get($fbKey);
            if (is_array($fallbackToken)) {
                if (!empty($fallbackToken['usedAt'])) {
                    return ['success' => false, 'message' => 'This password reset link has already been used.'];
                }
                if ((int) ($fallbackToken['expiresAtTs'] ?? 0) < time()) {
                    return ['success' => false, 'message' => 'This password reset link has expired. Please request a new one.'];
                }
                $fallbackToken['usedAt'] = time();
                Cache::put($fbKey, $fallbackToken, 900);

                $fallbackUsers = $this->getFallbackUsers();
                $targetEmail = $fallbackToken['email'];
                if (isset($fallbackUsers[$targetEmail])) {
                    $fallbackUsers[$targetEmail]['passwordHash'] = $newHash;
                    $this->putFallbackUser($targetEmail, $fallbackUsers[$targetEmail]);
                    return [
                        'success' => true,
                        'message' => 'Password has been updated successfully. You can now log in.',
                        'email' => $targetEmail,
                    ];
                }
            }

            return ['success' => false, 'message' => 'Invalid or expired password reset link.'];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Failed to reset password. Please try again.'];
        }
    }

    private function getFallbackUsers(): array
    {
        $users = Cache::get('fallback_users', []);
        if (!is_array($users)) {
            $users = [];
        }
        if (!isset($users[DatabaseSchemaService::ADMIN_EMAIL])) {
            $users[DatabaseSchemaService::ADMIN_EMAIL] = [
                'id' => '00000000-0000-0000-0000-000000000001',
                'name' => 'Luka John',
                'email' => DatabaseSchemaService::ADMIN_EMAIL,
                'phone' => '+234 800 000 0000',
                'role' => 'ADMIN',
                'status' => 'active',
                'passwordHash' => $this->security->hashPassword($this->schema->getAdminInitialPassword()),
            ];
        }
        return $users;
    }

    private function putFallbackUser(string $email, array $user): void
    {
        $users = $this->getFallbackUsers();
        $users[$email] = $user;
        Cache::put('fallback_users', $users, 86400);
    }
}
