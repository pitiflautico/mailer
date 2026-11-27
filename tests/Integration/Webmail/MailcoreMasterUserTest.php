<?php

namespace Tests\Integration\Webmail;

use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Webmail\MailConnector;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Real master-user login against the dev Dovecot (docker/dovecot/dovecot.conf,
 * master "pit-webmail" / "devmaster") and sending through Mailpit.
 */
class MailcoreMasterUserTest extends TestCase
{
    use DevServers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServer('127.0.0.1', 1993);
        $this->requireServer('127.0.0.1', 1025);
        $this->seed(RolesSeeder::class);

        config([
            'webmail.mailcore.master_user' => 'pit-webmail',
            'webmail.mailcore.master_password' => 'devmaster',
            'webmail.mailcore.imap' => ['host' => '127.0.0.1', 'port' => 1993, 'encryption' => 'ssl', 'validate_cert' => false],
            'webmail.mailcore.smtp' => ['host' => '127.0.0.1', 'port' => 1025, 'encryption' => 'none', 'validate_cert' => false, 'auth' => false],
            'webmail.allow_private_hosts' => true,
        ]);
    }

    public function test_admin_opens_a_mailbox_without_its_password_and_sends_as_it(): void
    {
        $email = $this->freshUser();
        $domain = Domain::withoutEvents(fn () => Domain::create(['name' => 'local.test']));
        $mailbox = Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id, 'local_part' => explode('@', $email)[0], 'email' => $email,
            'password' => 'nadie-la-sabe', 'is_active' => true, 'can_send' => false,
        ]));
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@x.test', 'password' => 'secret-password', 'is_active' => true]);
        $admin->assignRole(User::ROLE_ADMIN);

        $this->actingAs($admin)
            ->postJson("/mail/api/mailcore/mailboxes/{$mailbox->id}/connect")
            ->assertOk();

        $account = $admin->mailAccounts()->firstOrFail();
        $connector = app(MailConnector::class);

        $folders = array_map(fn ($f) => $f->path, $connector->store($account)->folders());
        $this->assertContains('INBOX', $folders);

        $subject = 'Master '.bin2hex(random_bytes(4));
        $connector->sender($account)->send((new Email)->from($email)->to('luis@example.com')->subject($subject)->text('hola'));

        $found = Http::get('http://127.0.0.1:8025/api/v1/search', ['query' => "subject:\"{$subject}\""])->json('messages_count');
        $this->assertSame(1, $found);
    }
}
