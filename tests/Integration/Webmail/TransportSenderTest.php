<?php

namespace Tests\Integration\Webmail;

use App\Webmail\Drivers\SmtpOutgoingDriver;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Security\HostGuard;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** Sends through the dev Mailpit from docker-compose; skipped when it is down. */
class TransportSenderTest extends TestCase
{
    use DevServers;

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->smtpConfig();
        $this->requireServer($config['host'], $config['port']);
    }

    private function driver(): SmtpOutgoingDriver
    {
        return new SmtpOutgoingDriver(new HostGuard([1025], true));
    }

    public function test_smtp_send_reaches_mailpit(): void
    {
        $subject = 'Prueba '.bin2hex(random_bytes(4));
        $sender = $this->driver()->sender($this->smtpConfig());

        $sender->testConnection();
        $messageId = $sender->send((new Email)
            ->from('ana@local.test')
            ->to('luis@example.com')
            ->subject($subject)
            ->text('Hola'));

        $this->assertNotEmpty($messageId);

        $search = Http::get('http://127.0.0.1:8025/api/v1/search', ['query' => "subject:\"{$subject}\""])->json();
        $this->assertSame(1, $search['messages_count'] ?? null, 'Message not found in Mailpit');
    }

    public function test_unreachable_smtp_raises_connection_failed(): void
    {
        $this->expectException(ConnectionFailed::class);
        $this->driver()->sender([...$this->smtpConfig(), 'port' => 1])->testConnection();
    }
}
