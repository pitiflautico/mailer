<?php

namespace Tests\Integration\Webmail;

use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Stores\ImapStore;
use App\Webmail\Sync\AccountSynchronizer;
use App\Webmail\Sync\SyncResult;
use DirectoryTree\ImapEngine\Mailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sync engine against the dev Dovecot from docker-compose; skipped when it is down. */
class SyncIntegrationTest extends TestCase
{
    use DevServers, RefreshDatabase;

    private string $imapUser;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->imapConfig();
        $this->requireServer($config['host'], $config['port']);

        config(['webmail.allow_private_hosts' => true, 'webmail.dev_ports' => [1993, 1025]]);

        $this->imapUser = $this->freshUser();

        $user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $account = new MailAccount([
            'name' => 'Dev',
            'email' => $this->imapUser,
            'incoming_driver' => 'imap',
            'incoming_config' => $this->imapConfig($this->imapUser),
            'outgoing_driver' => 'smtp',
            'outgoing_config' => $this->smtpConfig(),
        ]);
        $account->user_id = $user->id;
        $account->save();
        $this->account = $account;
    }

    private function raw(string $subject, array $headers = [], string $body = 'Hola desde el test'): string
    {
        $headers = array_merge([
            'From' => 'Luis Pérez <luis@example.com>',
            'To' => 'Ana <ana@local.test>',
            'Subject' => $subject,
            'Date' => 'Fri, 27 Nov 2026 10:00:00 +0100',
            'Message-ID' => '<'.bin2hex(random_bytes(6)).'@example.com>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=utf-8',
        ], $headers);

        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }

        return implode("\r\n", $lines)."\r\n\r\n".$body."\r\n";
    }

    private function append(string $raw, array $flags = [], string $folder = 'INBOX'): void
    {
        $mailbox = new Mailbox($this->imapConfig($this->imapUser));
        $mailbox->folders()->findOrFail($folder)->messages()->append($raw, $flags ?: null);
        $mailbox->disconnect();
    }

    private function remote(): ImapStore
    {
        return new ImapStore($this->imapConfig($this->imapUser));
    }

    private function sync(): SyncResult
    {
        return app(AccountSynchronizer::class)->sync($this->account->fresh());
    }

    public function test_seed_sync_change_flags_elsewhere_and_resync(): void
    {
        $this->append($this->raw('Primero', ['Message-ID' => '<root@example.com>']));
        $this->append($this->raw('Re: Primero', ['Message-ID' => '<re1@example.com>', 'In-Reply-To' => '<root@example.com>', 'References' => '<root@example.com>']), ['\\Seen']);
        $this->append($this->raw('Para borrar'));

        $this->assertSame(SyncResult::Synced, $this->sync());

        $inbox = $this->account->folders()->where('path', 'INBOX')->firstOrFail();
        $this->assertSame(3, $inbox->messages()->count());
        $this->assertSame(3, $inbox->total_count);
        $this->assertSame(2, $inbox->unseen_count);
        $this->assertGreaterThan(0, $inbox->uid_validity);

        $keys = $inbox->messages()->pluck('thread_key', 'subject');
        $this->assertSame('root@example.com', $keys['Primero']);
        $this->assertSame('root@example.com', $keys['Re: Primero']);
        $this->assertSame('Hola desde el test', MailMessage::where('subject', 'Primero')->value('snippet'));
        $this->assertSame('Luis Pérez', MailMessage::where('subject', 'Primero')->value('from_name'));

        // Another connection (another client) changes flags and expunges.
        $other = $this->remote();
        $uids = $inbox->messages()->pluck('uid', 'subject');
        $other->addFlags('INBOX', [$uids['Primero']], ['\\Seen', '\\Flagged']);
        $other->expunge('INBOX', [$uids['Para borrar']]);

        $this->append($this->raw('Nuevo'));
        $this->assertSame(SyncResult::Synced, $this->sync());

        $inbox->refresh();
        $primero = $inbox->messages()->where('subject', 'Primero')->first();
        $this->assertTrue($primero->is_seen);
        $this->assertTrue($primero->is_flagged);
        $this->assertNull($inbox->messages()->where('subject', 'Para borrar')->first());
        $this->assertNotNull($inbox->messages()->where('subject', 'Nuevo')->first());
        $this->assertSame(3, $inbox->messages()->count());
        $this->assertSame(3, $inbox->total_count);
        $this->assertNull($this->account->fresh()->last_error);
    }

    public function test_folder_created_remotely_is_picked_up(): void
    {
        $this->sync();
        $this->remote()->createFolder('Proyectos');
        $this->append($this->raw('En carpeta'), [], 'Proyectos');

        $this->sync();

        $folder = $this->account->folders()->where('path', 'Proyectos')->first();
        $this->assertNotNull($folder);
        $this->assertNull($folder->role);
        $this->assertSame(1, $folder->messages()->count());
    }

    public function test_wrong_password_is_stored_as_last_error(): void
    {
        $this->account->incoming_config = [...$this->imapConfig($this->imapUser), 'password' => 'wrong'];
        $this->account->save();

        $this->assertSame(SyncResult::Failed, $this->sync());
        $this->assertNotEmpty($this->account->fresh()->last_error);
        $this->assertNull($this->account->fresh()->last_synced_at);
    }
}
