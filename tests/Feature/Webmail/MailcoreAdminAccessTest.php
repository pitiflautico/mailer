<?php

namespace Tests\Feature\Webmail;

use App\Models\Domain;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\User;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Admin-only access to this server's mailboxes through the Dovecot master user. */
class MailcoreAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config([
            'webmail.mailcore.master_user' => 'pit-webmail',
            'webmail.mailcore.master_password' => 'devmaster',
        ]);
    }

    private function user(bool $admin, string $email): User
    {
        $user = User::create(['name' => 'U', 'email' => $email, 'password' => 'secret-password', 'is_active' => true]);
        if ($admin) {
            $user->assignRole(User::ROLE_ADMIN);
        }

        return $user;
    }

    private function mailbox(string $email = 'ventas@empresa.test', bool $active = true): Mailbox
    {
        $domain = Domain::withoutEvents(fn () => Domain::create(['name' => explode('@', $email)[1]]));

        return Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id,
            'local_part' => explode('@', $email)[0],
            'email' => $email,
            'password' => 'irrelevant',
            'is_active' => $active,
            'can_send' => false,
        ]));
    }

    public function test_non_admin_cannot_create_a_master_user_account(): void
    {
        $mailbox = $this->mailbox();

        $this->actingAs($this->user(false, 'u@x.test'))
            ->postJson('/mail/api/accounts', [
                'name' => 'Ventas', 'email' => $mailbox->email,
                'incoming_driver' => 'mailcore', 'incoming' => ['mailbox_id' => $mailbox->id],
                'outgoing_driver' => 'mailcore', 'outgoing' => ['mailbox_id' => $mailbox->id],
            ])
            ->assertForbidden();

        $this->assertSame(0, MailAccount::count());
    }

    public function test_non_admin_cannot_list_or_connect_mailcore_mailboxes(): void
    {
        $mailbox = $this->mailbox();
        $user = $this->user(false, 'u@x.test');

        $this->actingAs($user)->getJson('/mail/api/mailcore/mailboxes')->assertForbidden();
        $this->actingAs($user)->postJson("/mail/api/mailcore/mailboxes/{$mailbox->id}/connect")->assertForbidden();
    }

    public function test_master_preset_is_only_offered_to_admins(): void
    {
        $keys = fn (User $u) => collect($this->actingAs($u)->getJson('/mail/api/providers')->json())->pluck('key');

        $this->assertContains('mailcore_admin', $keys($this->user(true, 'a@x.test')));
        $this->assertNotContains('mailcore_admin', $keys($this->user(false, 'u@x.test')));
    }

    public function test_revoking_admin_role_revokes_access_on_next_connection(): void
    {
        $admin = $this->user(true, 'a@x.test');
        $mailbox = $this->mailbox();
        $account = $admin->mailAccounts()->create([
            'name' => 'Ventas', 'email' => $mailbox->email,
            'incoming_driver' => 'mailcore', 'incoming_config' => ['mailbox_id' => $mailbox->id],
            'outgoing_driver' => 'mailcore', 'outgoing_config' => ['mailbox_id' => $mailbox->id],
        ]);

        $admin->removeRole(User::ROLE_ADMIN);

        $this->expectException(ConnectionFailed::class);
        app(MailConnector::class)->store($account->fresh());
    }

    public function test_inactive_or_missing_mailbox_cannot_be_opened(): void
    {
        $admin = $this->user(true, 'a@x.test');
        $mailbox = $this->mailbox(active: false);
        $account = $admin->mailAccounts()->create([
            'name' => 'Ventas', 'email' => $mailbox->email,
            'incoming_driver' => 'mailcore', 'incoming_config' => ['mailbox_id' => $mailbox->id],
            'outgoing_driver' => 'mailcore', 'outgoing_config' => ['mailbox_id' => $mailbox->id],
        ]);

        try {
            app(MailConnector::class)->store($account);
            $this->fail('Inactive mailbox should be refused');
        } catch (ConnectionFailed $e) {
            $this->assertStringContainsString('desactivado', $e->getMessage());
        }
    }

    public function test_unconfigured_master_user_gives_a_clear_error(): void
    {
        config(['webmail.mailcore.master_password' => null]);
        $admin = $this->user(true, 'a@x.test');
        $mailbox = $this->mailbox();

        $this->actingAs($admin)
            ->postJson("/mail/api/mailcore/mailboxes/{$mailbox->id}/connect")
            ->assertStatus(502)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'WEBMAIL_MASTER_PASSWORD'));
    }

    public function test_master_password_is_never_stored_in_the_account(): void
    {
        $admin = $this->user(true, 'a@x.test');
        $mailbox = $this->mailbox();
        $account = $admin->mailAccounts()->create([
            'name' => 'Ventas', 'email' => $mailbox->email,
            'incoming_driver' => 'mailcore', 'incoming_config' => ['mailbox_id' => $mailbox->id],
            'outgoing_driver' => 'mailcore', 'outgoing_config' => ['mailbox_id' => $mailbox->id],
        ]);

        $this->assertSame(['mailbox_id' => $mailbox->id], $account->fresh()->incoming_config);
        $this->assertStringNotContainsString('devmaster', json_encode($account->fresh()->getAttributes()));
    }
}
