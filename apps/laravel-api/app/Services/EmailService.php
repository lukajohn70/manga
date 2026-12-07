<?php

namespace App\Services;

use App\Support\EnvLoader;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class EmailService
{
    private function normalizeMailHost(?string $host): string
    {
        if (!$host) {
            return 'manga.jlm.com.ng';
        }
        $clean = strtolower(trim($host));
        if (in_array($clean, ['mail.manga.jlm.com.ng', 'smtp.manga.jlm.com.ng', 'mail.jlm.com.ng'], true)) {
            return 'manga.jlm.com.ng';
        }
        return trim($host);
    }

    private function isProcOpenAvailable(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        return !in_array('proc_open', $disabled, true);
    }

    private function canUseLocalMta(): bool
    {
        return (is_executable('/usr/sbin/sendmail') && $this->isProcOpenAvailable())
            || function_exists('mail');
    }

    public function getEmailConfig(bool $forceRefresh = false): array
    {
        if ($forceRefresh && !app()->environment('testing')) {
            EnvLoader::loadFallbackEnvFiles(true);
        } elseif (!app()->environment('testing')) {
            EnvLoader::loadFallbackEnvFiles(false);
        }

        $rawHost = EnvLoader::getEnv('SMTP_HOST') ?? EnvLoader::getEnv('MAIL_HOST');
        $host = $rawHost ? $this->normalizeMailHost($rawHost) : null;
        $port = (int) (EnvLoader::getEnv('SMTP_PORT') ?? EnvLoader::getEnv('MAIL_PORT') ?? 465);
        $secure = EnvLoader::getEnv('SMTP_SECURE') === 'true' || $port === 465;
        $user = EnvLoader::stripQuotes((string) (EnvLoader::getEnv('SMTP_USER') ?? EnvLoader::getEnv('MAIL_USER') ?? EnvLoader::getEnv('MAIL_USERNAME') ?? ''));
        $pass = EnvLoader::stripQuotes((string) (EnvLoader::getEnv('SMTP_PASS') ?? EnvLoader::getEnv('MAIL_PASS') ?? EnvLoader::getEnv('MAIL_PASSWORD') ?? ''));
        $fromName = EnvLoader::stripQuotes((string) (EnvLoader::getEnv('MAIL_FROM_NAME') ?? 'MANGA MARKETSQUARE'));
        $rawFrom = EnvLoader::stripQuotes((string) (EnvLoader::getEnv('MAIL_FROM_ADDRESS') ?? ''));

        $fromAddress = ($rawFrom === '' || str_ends_with($rawFrom, '@manga.jlm.com.ng'))
            ? 'support@jlm.com.ng'
            : $rawFrom;

        $isConfigured = (
            $host !== null && $host !== '' &&
            $user !== '' &&
            $pass !== '' &&
            $pass !== 'YourEmailPasswordHere' &&
            $pass !== 'YourActualPassword'
        );

        return [
            'host' => $host,
            'port' => $port,
            'secure' => $secure,
            'user' => $user !== '' ? $user : null,
            'pass' => $pass !== '' ? $pass : null,
            'fromName' => $fromName,
            'fromAddress' => $fromAddress,
            'isConfigured' => $isConfigured,
        ];
    }

    private function buildTransport(string $host, int $port, bool $tlsImplicit, ?string $user = null, ?string $pass = null): EsmtpTransport
    {
        $transport = new EsmtpTransport($host, $port, $tlsImplicit);
        if ($user !== null && $user !== '' && $pass !== null && $pass !== '') {
            $transport->setUsername($user);
            $transport->setPassword($pass);
        }
        $stream = $transport->getStream();
        if (method_exists($stream, 'setStreamOptions')) {
            $stream->setStreamOptions([
                'ssl' => [
                    'allow_self_signed' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);
        }
        return $transport;
    }

    /**
     * Dispatch via cPanel's local MTA (localhost:25 relay, sendmail binary, or PHP mail()) without SMTP login keys.
     */
    private function dispatchViaLocalMta(Email $message, string $to, string $subject, string $html, string $fromName, string $fromAddress): array
    {
        $errors = [];

        // 1. Try unauthenticated local Exim SMTP relay on 127.0.0.1:25
        foreach (['127.0.0.1', 'localhost'] as $localHost) {
            try {
                $localSmtp = $this->buildTransport($localHost, 25, false);
                (new Mailer($localSmtp))->send($message);
                return [
                    'success' => true,
                    'simulated' => false,
                    'transport' => "local_smtp_{$localHost}_25",
                    'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('local-smtp-' . time()),
                ];
            } catch (\Throwable $e) {
                $errors[] = "{$localHost}:25 -> {$e->getMessage()}";
            }
        }

        // 2. Try local /usr/sbin/sendmail binary if proc_open is allowed
        if (is_executable('/usr/sbin/sendmail') && $this->isProcOpenAvailable()) {
            try {
                $sendmail = new SendmailTransport('/usr/sbin/sendmail -bs -i');
                (new Mailer($sendmail))->send($message);
                return [
                    'success' => true,
                    'simulated' => false,
                    'transport' => 'sendmail',
                    'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('sendmail-' . time()),
                ];
            } catch (\Throwable $e) {
                $errors[] = "sendmail -> {$e->getMessage()}";
            }
        }

        // 3. Fallback to PHP native mail() (works on shared hosting even when proc_open is disabled)
        if (function_exists('mail')) {
            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $safeFromName = str_replace(["\r", "\n", '"'], '', $fromName);
            $safeFromAddr = filter_var($fromAddress, FILTER_VALIDATE_EMAIL) ?: 'support@jlm.com.ng';
            $headers = implode("\r\n", [
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                "From: \"{$safeFromName}\" <{$safeFromAddr}>",
                "Reply-To: {$safeFromAddr}",
                'X-Mailer: Manga-Laravel-PHP',
            ]);

            $sent = @mail($to, $encodedSubject, $html, $headers, "-f{$safeFromAddr}")
                || @mail($to, $encodedSubject, $html, $headers);
            if ($sent) {
                return [
                    'success' => true,
                    'simulated' => false,
                    'transport' => 'php_mail',
                    'messageId' => 'php-mail-' . time() . '-' . bin2hex(random_bytes(4)),
                ];
            }
            $errors[] = 'php mail() returned false';
        }

        return [
            'success' => false,
            'simulated' => false,
            'error' => implode(' | ', $errors),
        ];
    }

    public function sendEmail(string $to, string $subject, string $html, string $text): array
    {
        if (app()->environment('testing') && config('mail.default') === 'array') {
            return [
                'success' => true,
                'simulated' => true,
                'messageId' => 'testing-' . time() . '-' . bin2hex(random_bytes(4)),
            ];
        }

        $config = $this->getEmailConfig();
        $message = (new Email())
            ->from(new Address($config['fromAddress'], $config['fromName']))
            ->sender($config['fromAddress'])
            ->replyTo($config['fromAddress'])
            ->to($to)
            ->subject($subject)
            ->html($html)
            ->text($text);

        $smtpErrors = [];

        if ($config['isConfigured'] && $config['host'] && $config['user'] && $config['pass']) {
            try {
                $transport = $this->buildTransport(
                    $config['host'],
                    $config['port'],
                    $config['secure'],
                    $config['user'],
                    $config['pass']
                );
                (new Mailer($transport))->send($message);
                return [
                    'success' => true,
                    'simulated' => false,
                    'transport' => 'smtp_primary',
                    'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('smtp-' . time()),
                ];
            } catch (\Throwable $primaryErr) {
                $smtpErrors[] = "Port {$config['port']}: {$primaryErr->getMessage()}";
                if ((int) $config['port'] !== 587) {
                    try {
                        $fallback = $this->buildTransport(
                            $config['host'],
                            587,
                            false,
                            $config['user'],
                            $config['pass']
                        );
                        (new Mailer($fallback))->send($message);
                        return [
                            'success' => true,
                            'simulated' => false,
                            'transport' => 'smtp_587',
                            'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('smtp-587-' . time()),
                        ];
                    } catch (\Throwable $fbErr) {
                        $smtpErrors[] = "Port 587: {$fbErr->getMessage()}";
                    }
                }
            }
        }

        // Fall back to passwordless cPanel local MTA / sendmail / PHP mail()
        if ($this->canUseLocalMta()) {
            $localResult = $this->dispatchViaLocalMta(
                $message,
                $to,
                $subject,
                $html,
                $config['fromName'],
                $config['fromAddress']
            );
            if ($localResult['success']) {
                return $localResult;
            }
            if (!empty($smtpErrors)) {
                $localResult['error'] = implode(' | ', $smtpErrors) . ' | Local MTA: ' . ($localResult['error'] ?? 'failed');
            }
            return $localResult;
        }

        if (!empty($smtpErrors)) {
            return [
                'success' => false,
                'simulated' => false,
                'error' => implode(' | ', $smtpErrors),
            ];
        }

        return [
            'success' => true,
            'simulated' => true,
            'messageId' => 'simulated-' . time() . '-' . bin2hex(random_bytes(4)),
        ];
    }

    public function sendVerificationOtpEmail(string $to, string $otp): array
    {
        $tpl = EmailTemplates::renderOtpEmailTemplate($otp, $to);
        return $this->sendEmail($to, $tpl['subject'], $tpl['html'], $tpl['text']);
    }

    public function sendPasswordResetEmail(string $to, string $token, string $portal = 'account'): array
    {
        $baseUrl = EnvLoader::getEnv('NEXT_PUBLIC_STORE_URL') ?? 'https://manga.jlm.com.ng';
        $loginPath = match ($portal) {
            'admin' => '/admin/login',
            'merchant' => '/merchant/login',
            default => '/account/login',
        };
        $resetUrl = $baseUrl . $loginPath . '?token=' . urlencode($token) . '&email=' . urlencode($to);
        $tpl = EmailTemplates::renderPasswordResetEmailTemplate($resetUrl, $to, $token);
        return $this->sendEmail($to, $tpl['subject'], $tpl['html'], $tpl['text']);
    }

    public function sendOrderConfirmationEmail(array $order): array
    {
        $baseUrl = EnvLoader::getEnv('NEXT_PUBLIC_STORE_URL') ?? 'https://manga.jlm.com.ng';
        $order['trackingUrl'] = $baseUrl . '/track-order?ref=' . urlencode((string) $order['orderNumber']);
        $tpl = EmailTemplates::renderOrderConfirmationEmailTemplate($order);
        return $this->sendEmail((string) $order['customerEmail'], $tpl['subject'], $tpl['html'], $tpl['text']);
    }

    public function sendMerchantWelcomeEmail(array $merchant): array
    {
        $tpl = EmailTemplates::renderMerchantWelcomeEmailTemplate($merchant);
        return $this->sendEmail((string) $merchant['email'], $tpl['subject'], $tpl['html'], $tpl['text']);
    }

    public function sendTestEmail(string $to): array
    {
        $tpl = EmailTemplates::renderTestEmailTemplate($to);
        return $this->sendEmail($to, $tpl['subject'], $tpl['html'], $tpl['text']);
    }

    public function verifySmtpConnection(): array
    {
        $config = $this->getEmailConfig();
        $smtpErrors = [];

        if ($config['isConfigured'] && $config['host'] && $config['user'] && $config['pass']) {
            try {
                $transport = $this->buildTransport(
                    $config['host'],
                    $config['port'],
                    $config['secure'],
                    $config['user'],
                    $config['pass']
                );
                $transport->start();
                $transport->stop();
                return [
                    'configured' => true,
                    'connected' => true,
                    'transport' => 'smtp',
                    'host' => $config['host'],
                    'port' => $config['port'],
                    'user' => $config['user'],
                ];
            } catch (\Throwable $primaryErr) {
                $smtpErrors[] = "Port {$config['port']} failed: {$primaryErr->getMessage()}";
                if ((int) $config['port'] !== 587) {
                    try {
                        $fallback = $this->buildTransport($config['host'], 587, false, $config['user'], $config['pass']);
                        $fallback->start();
                        $fallback->stop();
                        return [
                            'configured' => true,
                            'connected' => true,
                            'transport' => 'smtp_587',
                            'host' => $config['host'],
                            'port' => 587,
                            'user' => $config['user'],
                        ];
                    } catch (\Throwable $fbErr) {
                        $smtpErrors[] = "Port 587 failed: {$fbErr->getMessage()}";
                    }
                }
            }
        }

        // Check passwordless local Exim SMTP relay on 127.0.0.1:25
        try {
            $localSmtp = $this->buildTransport('127.0.0.1', 25, false);
            $localSmtp->start();
            $localSmtp->stop();
            return [
                'configured' => true,
                'connected' => true,
                'transport' => 'local_smtp_25',
                'host' => '127.0.0.1',
                'port' => 25,
                'user' => 'Local Server MTA (No-Auth)',
            ];
        } catch (\Throwable) {
        }

        if ($this->canUseLocalMta()) {
            return [
                'configured' => true,
                'connected' => true,
                'transport' => is_executable('/usr/sbin/sendmail') && $this->isProcOpenAvailable() ? 'sendmail' : 'php_mail',
                'host' => 'localhost',
                'port' => 25,
                'user' => 'cPanel Local Mail (No-Auth)',
            ];
        }

        return [
            'configured' => $config['isConfigured'],
            'connected' => false,
            'host' => $config['host'] ?: 'Not configured',
            'port' => $config['port'],
            'user' => $config['user'] ?: 'None',
            'error' => !empty($smtpErrors)
                ? implode(' | ', $smtpErrors)
                : 'No SMTP credentials or local mail transport available.',
        ];
    }
}
