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

/** Sign-in with a Nebulio mailbox; the admin grants or revokes webmail access per mailbox. */
class MailboxLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['webmail.mailcore.master_user' => 'pit-webmail', 'webmail.mailcore.master_password' => 'devmaster']);
    }

    private function mailbox(string $email = 'ventas@nebulio.test', bool $access = true, bool $active = true): Mailbox
    {
        $domain = Domain::withoutEvents(fn () => Domain::firstOrCreate(['name' => explode('@', $email)[1]]));

        return Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id,
            'local_part' => explode('@', $email)[0],
            'email' => $email,
            'password' => 'clave-del-buzon', // hashed by the model as {ARGON2ID}..., as Dovecot reads it
            'is_active' => $active,
            'can_send' => false,
            'webmail_access' => $access,
        ]));
    }

    private function login(string $email, string $password = 'clave-del-buzon')
    {
        return $this->post('/mail/login', ['email' => $email, 'password' => $password]);
    }

    public function test_mailbox_signs_in_with_its_own_password_and_gets_its_mailbox_linked(): void
    {
        $mailbox = $this->mailbox();
        $this->assertStringStartsWith('{ARGON2ID}$argon2id$', $mailbox->getRawOriginal('password'));

        $this->login('Ventas@Nebulio.test')->assertRedirect(route('mail.inbox'));

        $user = User::where('mailbox_id', $mailbox->id)->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->isAdmin());
        $account = $user->mailAccounts()->sole();
        $this->assertSame(['mailcore', ['mailbox_id' => $mailbox->id]], [$account->incoming_driver, $account->incoming_config]);
        $this->assertStringNotContainsString('devmaster', json_encode($account->getAttributes()));
    }

    public function test_signing_in_again_reuses_the_same_user_and_account(): void
    {
        $this->mailbox();
        $this->login('ventas@nebulio.test');
        $this->post('/mail/logout');
        $this->login('ventas@nebulio.test');

        $this->assertSame(1, User::count());
        $this->assertSame(1, MailAccount::count());
    }

    public function test_right_password_without_access_says_so_and_creates_nothing(): void
    {
        $this->mailbox(access: false);

        $this->login('ventas@nebulio.test')->assertSessionHasErrors(['email' => 'Tu buzón no tiene acceso al webmail. Pídeselo al administrador.']);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_wrong_password_gives_the_generic_error(): void
    {
        $this->mailbox(access: false);

        $this->login('ventas@nebulio.test', 'otra')->assertSessionHasErrors(['email' => 'Email o contraseña incorrectos.']);
        $this->assertGuest();
    }

    public function test_inactive_mailbox_cannot_sign_in(): void
    {
        $this->mailbox(active: false);

        $this->login('ventas@nebulio.test')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_mailbox_password_never_takes_over_an_existing_pit_user(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'ventas@nebulio.test', 'password' => 'otra-clave-admin', 'is_active' => true]);
        $admin->assignRole(User::ROLE_ADMIN);
        $this->mailbox();

        $this->login('ventas@nebulio.test')->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull($admin->fresh()->mailbox_id);
    }

    public function test_revoking_access_ends_the_session_on_the_next_request(): void
    {
        $mailbox = $this->mailbox();
        $this->login('ventas@nebulio.test');
        $this->getJson('/mail/api/accounts')->assertOk();

        $mailbox->update(['webmail_access' => false]);

        $this->getJson('/mail/api/accounts')->assertStatus(401);
        $this->assertGuest();
    }

    public function test_revoked_access_redirects_pages_to_login(): void
    {
        $mailbox = $this->mailbox();
        $this->login('ventas@nebulio.test');
        $mailbox->update(['is_active' => false]);

        $this->get('/mail')->assertRedirect(route('mail.login'));
        $this->assertGuest();
    }

    public function test_revoked_mailbox_account_stops_connecting(): void
    {
        $mailbox = $this->mailbox();
        $this->login('ventas@nebulio.test');
        $account = MailAccount::sole();

        $mailbox->update(['webmail_access' => false]);

        $this->expectException(ConnectionFailed::class);
        app(MailConnector::class)->store($account->fresh());
    }

    public function test_mailbox_user_cannot_open_another_mailbox(): void
    {
        $this->mailbox();
        $other = $this->mailbox('direccion@nebulio.test');
        $this->login('ventas@nebulio.test');

        $this->postJson('/mail/api/accounts', [
            'name' => 'Dirección', 'email' => $other->email,
            'incoming_driver' => 'mailcore', 'incoming' => ['mailbox_id' => $other->id],
            'outgoing_driver' => 'mailcore', 'outgoing' => ['mailbox_id' => $other->id],
        ])->assertForbidden();
        $this->getJson('/mail/api/mailcore/mailboxes')->assertForbidden();
        $this->postJson("/mail/api/mailcore/mailboxes/{$other->id}/connect")->assertForbidden();

        $this->assertSame(1, MailAccount::count());
    }

    public function test_mailbox_user_cannot_enter_the_admin_panel(): void
    {
        $this->mailbox();
        $this->login('ventas@nebulio.test');

        $this->get('/admin')->assertForbidden();
    }
}
