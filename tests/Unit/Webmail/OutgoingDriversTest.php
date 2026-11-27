<?php

namespace Tests\Unit\Webmail;

use App\Webmail\Drivers\MailjetOutgoingDriver;
use App\Webmail\Drivers\SmtpOutgoingDriver;
use App\Webmail\Security\HostGuard;
use Symfony\Component\Mailer\Bridge\Mailjet\Transport\MailjetApiTransport;
use Tests\TestCase;

class OutgoingDriversTest extends TestCase
{
    public function test_smtp_driver_builds_implicit_tls_transport(): void
    {
        $driver = new SmtpOutgoingDriver(new HostGuard([465], false));
        $transport = $driver->transport([
            'host' => 'smtp.example.com', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'u', 'password' => 'p', 'validate_cert' => true,
        ]);

        $this->assertTrue($transport->getStream()->isTLS());
        $this->assertSame('u', $transport->getUsername());
    }

    public function test_smtp_driver_requires_tls_for_starttls(): void
    {
        $driver = new SmtpOutgoingDriver(new HostGuard([587], false));
        $transport = $driver->transport([
            'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls',
            'username' => 'u', 'password' => 'p', 'validate_cert' => true,
        ]);

        $this->assertFalse($transport->getStream()->isTLS());
        $this->assertTrue($transport->isTlsRequired());
    }

    public function test_cleartext_is_only_valid_in_dev_mode(): void
    {
        $prod = new SmtpOutgoingDriver(new HostGuard([587], false));
        $dev = new SmtpOutgoingDriver(new HostGuard([587], true));

        $this->assertNotContains('none', $this->inValues($prod->rules()['encryption']));
        $this->assertContains('none', $this->inValues($dev->rules()['encryption']));
        $this->assertSame(['accepted'], $prod->rules()['validate_cert']);
    }

    public function test_mailjet_driver_builds_api_transport_without_user_endpoints(): void
    {
        $driver = new MailjetOutgoingDriver;
        $config = ['api_key' => 'key', 'api_secret' => 'secret'];

        $this->assertInstanceOf(MailjetApiTransport::class, $driver->transport($config));
        $this->assertSame([], $driver->endpoints($config));
    }

    private function inValues(array $rules): array
    {
        foreach ($rules as $rule) {
            if ($rule instanceof \Illuminate\Validation\Rules\In) {
                preg_match_all('/"([^"]+)"/', (string) $rule, $m);

                return $m[1];
            }
        }

        return [];
    }
}
