<?php

namespace App\Services;

use App\Support\EnvLoader;
use Symfony\Component\Mailer\Mailer;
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

    private function buildTransport(string $host, int $port, bool $tlsImplicit, string $user, string $pass): EsmtpTransport
    {
        $transport = new EsmtpTransport($host, $port, $tlsImplicit);
        $transport->setUsername($user);
        $transport->setPassword($pass);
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

        if ($config['isConfigured'] && $config['host'] && $config['user'] && $config['pass']) {
            $message = (new Email())
                ->from(new Address($config['fromAddress'], $config['fromName']))
                ->sender($config['fromAddress'])
                ->replyTo($config['fromAddress'])
                ->to($to)
                ->subject($subject)
                ->html($html)
                ->text($text);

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
                    'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('smtp-' . time()),
                ];
            } catch (\Throwable $primaryErr) {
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
                            'messageId' => $message->getHeaders()->get('Message-ID')?->getBodyAsString() ?? ('smtp-587-' . time()),
                        ];
                    } catch (\Throwable $fbErr) {
                        return [
                            'success' => false,
                            'simulated' => false,
                            'error' => "Primary (port {$config['port']}): {$primaryErr->getMessage()} | Fallback (port 587): {$fbErr->getMessage()}",
                        ];
                    }
                }

                return [
                    'success' => false,
                    'simulated' => false,
                    'error' => $primaryErr->getMessage(),
                ];
            }
        }

        // Simulated fallback when SMTP isn't configured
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
        if (!$config['isConfigured'] || !$config['host'] || !$config['user'] || !$config['pass']) {
            return [
                'configured' => false,
                'connected' => false,
                'host' => $config['host'] ?: 'Not configured',
                'port' => $config['port'],
                'user' => $config['user'] ?: 'None',
                'error' => 'SMTP_HOST, SMTP_USER, or SMTP_PASS not set in environment or .env file.',
            ];
        }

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
                'host' => $config['host'],
                'port' => $config['port'],
                'user' => $config['user'],
            ];
        } catch (\Throwable $primaryErr) {
            if ((int) $config['port'] !== 587) {
                try {
                    $fallback = $this->buildTransport($config['host'], 587, false, $config['user'], $config['pass']);
                    $fallback->start();
                    $fallback->stop();
                    return [
                        'configured' => true,
                        'connected' => true,
                        'host' => $config['host'],
                        'port' => 587,
                        'user' => $config['user'],
                    ];
                } catch (\Throwable $fbErr) {
                    return [
                        'configured' => true,
                        'connected' => false,
                        'host' => $config['host'],
                        'port' => $config['port'],
                        'user' => $config['user'],
                        'error' => "Port {$config['port']} failed: {$primaryErr->getMessage()} | Port 587 failed: {$fbErr->getMessage()}",
                    ];
                }
            }

            return [
                'configured' => true,
                'connected' => false,
                'host' => $config['host'],
                'port' => $config['port'],
                'user' => $config['user'],
                'error' => $primaryErr->getMessage(),
            ];
        }
    }
}
