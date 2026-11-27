<?php

namespace Tests\Integration\Webmail;

/** Connection settings for the docker-compose dev servers (dovecot, mailpit). */
trait DevServers
{
    protected function imapConfig(string $user = 'ana@local.test'): array
    {
        return [
            'host' => env('WEBMAIL_TEST_IMAP_HOST', '127.0.0.1'),
            'port' => (int) env('WEBMAIL_TEST_IMAP_PORT', 1993),
            'encryption' => 'ssl',
            'username' => $user,
            'password' => env('WEBMAIL_TEST_IMAP_PASSWORD', 'devpass'),
            'validate_cert' => false,
        ];
    }

    protected function smtpConfig(): array
    {
        return [
            'host' => env('WEBMAIL_TEST_SMTP_HOST', '127.0.0.1'),
            'port' => (int) env('WEBMAIL_TEST_SMTP_PORT', 1025),
            'encryption' => 'none',
            'username' => null,
            'password' => null,
            'validate_cert' => false,
        ];
    }

    protected function requireServer(string $host, int $port): void
    {
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);

        if (! $socket) {
            $this->markTestSkipped("Dev server {$host}:{$port} not running (docker compose up -d dovecot mailpit)");
        }

        fclose($socket);
    }

    /** A fresh, unique user so every test starts with an empty mailbox. */
    protected function freshUser(): string
    {
        return 'test-'.bin2hex(random_bytes(6)).'@local.test';
    }
}
