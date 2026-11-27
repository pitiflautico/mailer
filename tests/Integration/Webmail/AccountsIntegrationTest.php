<?php

namespace Tests\Integration\Webmail;

use App\Models\MailAccount;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Creates an account against the real dev Dovecot + Mailpit (skipped when they are down). */
class AccountsIntegrationTest extends TestCase
{
    use DevServers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $imap = $this->imapConfig();
        $smtp = $this->smtpConfig();
        $this->requireServer($imap['host'], $imap['port']);
        $this->requireServer($smtp['host'], $smtp['port']);

        config([
            'webmail.allow_private_hosts' => true,
            'webmail.dev_ports' => [$imap['port'], $smtp['port']],
        ]);
    }

    public function test_creates_an_account_against_real_servers(): void
    {
        $user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $user->assignRole(User::ROLE_ADMIN);
        $email = $this->freshUser();

        $payload = [
            'name' => 'Dev',
            'email' => $email,
            'incoming_driver' => 'imap',
            'incoming' => [...$this->imapConfig($email)],
            'outgoing_driver' => 'smtp',
            'outgoing' => $this->smtpConfig(),
        ];

        $this->actingAs($user)->postJson('/mail/api/accounts/test', $payload)->assertOk();

        $this->actingAs($user)->postJson('/mail/api/accounts', $payload)
            ->assertCreated()
            ->assertJsonPath('email', $email);

        $this->assertSame(1, MailAccount::where('user_id', $user->id)->count());
    }

    public function test_wrong_password_is_reported_as_incoming_error(): void
    {
        $user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $user->assignRole(User::ROLE_ADMIN);
        $email = $this->freshUser();

        $this->actingAs($user)->postJson('/mail/api/accounts', [
            'name' => 'Dev',
            'email' => $email,
            'incoming_driver' => 'imap',
            'incoming' => [...$this->imapConfig($email), 'password' => 'wrong-password'],
            'outgoing_driver' => 'smtp',
            'outgoing' => $this->smtpConfig(),
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['incoming']]);

        $this->assertSame(0, MailAccount::count());
    }
}
