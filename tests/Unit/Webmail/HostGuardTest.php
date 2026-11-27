<?php

namespace Tests\Unit\Webmail;

use App\Webmail\Exceptions\HostNotAllowed;
use App\Webmail\Security\HostGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HostGuardTest extends TestCase
{
    private function guard(bool $allowPrivate = false, array $dns = []): HostGuard
    {
        return new HostGuard([25, 143, 465, 587, 993, 2525], $allowPrivate, [1993, 1025], fn (string $h) => $dns[$h] ?? []);
    }

    public function test_public_host_on_mail_port_is_allowed(): void
    {
        $this->guard(dns: ['imap.gmail.com' => ['142.250.1.108']])->check('imap.gmail.com', 993);
        $this->addToAssertionCount(1);
    }

    public function test_non_mail_port_is_refused(): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard(dns: ['example.com' => ['93.184.216.34']])->check('example.com', 6379);
    }

    #[DataProvider('internalAddresses')]
    public function test_internal_addresses_are_refused(string $ip): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard(dns: ['evil.test' => [$ip]])->check('evil.test', 993);
    }

    public static function internalAddresses(): array
    {
        return [['127.0.0.1'], ['10.0.0.5'], ['192.168.1.10'], ['172.16.0.1'], ['169.254.169.254'], ['::1'], ['0.0.0.0']];
    }

    public function test_literal_internal_ip_is_refused(): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard()->check('127.0.0.1', 993);
    }

    public function test_unresolvable_host_is_refused(): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard()->check('nope.invalid', 993);
    }

    public function test_host_with_injection_characters_is_refused(): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard(dns: ['a.com' => ['93.184.216.34']])->check('a.com/../x', 993);
    }

    public function test_dev_mode_allows_localhost_and_dev_ports(): void
    {
        $this->guard(allowPrivate: true)->check('127.0.0.1', 1993);
        $this->addToAssertionCount(1);
    }

    public function test_dev_ports_are_refused_outside_dev_mode(): void
    {
        $this->expectException(HostNotAllowed::class);
        $this->guard(dns: ['a.com' => ['93.184.216.34']])->check('a.com', 1993);
    }
}
