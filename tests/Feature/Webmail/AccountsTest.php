<?php

namespace Tests\Feature\Webmail;

use App\Models\MailAccount;
use App\Models\User;
use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Exceptions\HostNotAllowed;
use App\Webmail\MailConnector;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class AccountsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sup3r-secret-pass';

    /** @var list<array{0: string, 1: array}> */
    private array $storeCalls = [];

    /** @var list<array{0: string, 1: array}> */
    private array $senderCalls = [];

    private ?ConnectionFailed $incomingFailure = null;

    private ?ConnectionFailed $outgoingFailure = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $test = $this;
        $base = app(MailConnector::class);

        $this->app->instance(MailConnector::class, Mockery::mock($base)->makePartial()
            ->shouldReceive('storeFor')->andReturnUsing(function (string $driver, array $config) use ($test) {
                $test->storeCalls[] = [$driver, $config];
                $store = Mockery::mock(MailStore::class);
                $store->shouldReceive('testConnection')->andReturnUsing(function () use ($test) {
                    if ($test->incomingFailure) {
                        throw $test->incomingFailure;
                    }
                });

                return $store;
            })->getMock()
            ->shouldReceive('senderFor')->andReturnUsing(function (string $driver, array $config) use ($test) {
                $test->senderCalls[] = [$driver, $config];
                $sender = Mockery::mock(MailSender::class);
                $sender->shouldReceive('testConnection')->andReturnUsing(function () use ($test) {
                    if ($test->outgoingFailure) {
                        throw $test->outgoingFailure;
                    }
                });

                return $sender;
            })->getMock());
    }

    public function test_guests_are_redirected(): void
    {
        $this->get('/mail/settings/accounts')->assertRedirect('/mail/login');
        $this->getJson('/mail/api/accounts')->assertUnauthorized();
    }

    public function test_accounts_page_renders_inertia_component_without_credentials(): void
    {
        $user = $this->user();
        $this->account($user);

        $response = $this->actingAs($user)->get('/mail/settings/accounts');

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Accounts')
            ->has('accounts', 1)
            ->where('accounts.0.email', 'ana@example.com'));
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_providers_include_all_presets(): void
    {
        config(['webmail.mailcore_host' => 'mail.example.org']);

        $presets = collect($this->actingAs($this->user())->getJson('/mail/api/providers')->assertOk()->json())->keyBy('key');

        $this->assertSame(['mailcore_admin', 'mailcore', 'gmail', 'outlook', 'imap', 'mailjet'], $presets->keys()->all());
        $this->assertSame('MailCore (este servidor)', $presets['mailcore']['label']);
        $this->assertSame('mail.example.org', $presets['mailcore']['incoming']['host']);
        $this->assertSame(587, $presets['mailcore']['outgoing']['port']);
        $this->assertSame('starttls', $presets['mailcore']['outgoing']['encryption']);
        $this->assertSame('imap.gmail.com', $presets['gmail']['incoming']['host']);
        $this->assertSame(465, $presets['gmail']['outgoing']['port']);
        $this->assertStringContainsString('contraseña de aplicación', $presets['gmail']['help']);
        $this->assertSame('smtp.office365.com', $presets['outlook']['outgoing']['host']);
        $this->assertStringContainsString('OAuth', $presets['outlook']['help']);
        $this->assertSame('mailjet', $presets['mailjet']['outgoing_driver']);
        $this->assertStringContainsString('solo envía', $presets['mailjet']['help']);
    }

    public function test_mailcore_preset_host_falls_back_to_app_url(): void
    {
        config(['webmail.mailcore_host' => null, 'app.url' => 'https://correo.midominio.es']);

        $presets = collect($this->actingAs($this->user())->getJson('/mail/api/providers')->json())->keyBy('key');

        $this->assertSame('correo.midominio.es', $presets['mailcore']['incoming']['host']);
    }

    public function test_test_endpoint_checks_both_connections_without_saving(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/mail/api/accounts/test', $this->payload())
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertCount(1, $this->storeCalls);
        $this->assertCount(1, $this->senderCalls);
        $this->assertSame(0, MailAccount::count());
    }

    public function test_test_endpoint_reports_each_failure_separately(): void
    {
        $this->incomingFailure = ConnectionFailed::because('Credenciales IMAP incorrectas.');
        $this->outgoingFailure = HostNotAllowed::because('Puerto 22 no permitido.');

        $this->actingAs($this->user())->postJson('/mail/api/accounts/test', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.incoming.0', 'Credenciales IMAP incorrectas.')
            ->assertJsonPath('errors.outgoing.0', 'Puerto 22 no permitido.');
    }

    public function test_store_creates_account_with_encrypted_credentials_and_hides_them(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->postJson('/mail/api/accounts', $this->payload())
            ->assertCreated()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonPath('color', '#0b57d0')
            ->assertJsonMissingPath('incoming_config')
            ->assertJsonMissingPath('outgoing_config');

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());

        $account = MailAccount::firstOrFail();
        $this->assertSame($user->id, $account->user_id);
        $this->assertSame(self::SECRET, $account->incoming_config['password']);
        $this->assertStringNotContainsString(self::SECRET, (string) $account->getRawOriginal('incoming_config'));

        $listing = $this->actingAs($user)->getJson('/mail/api/accounts')->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $listing->getContent());
    }

    public function test_store_with_mailjet_output(): void
    {
        $payload = $this->payload();
        $payload['outgoing_driver'] = 'mailjet';
        $payload['outgoing'] = ['api_key' => 'key-123', 'api_secret' => 'mj-secret-456'];

        $response = $this->actingAs($this->user())->postJson('/mail/api/accounts', $payload)->assertCreated();

        $this->assertStringNotContainsString('mj-secret-456', $response->getContent());
        $this->assertSame('mailjet', MailAccount::firstOrFail()->outgoing_driver);
        $this->assertSame('mailjet', $this->senderCalls[0][0]);
    }

    public function test_store_is_refused_when_a_connection_fails(): void
    {
        $this->outgoingFailure = ConnectionFailed::because('SMTP rechazó la autenticación.');

        $this->actingAs($this->user())->postJson('/mail/api/accounts', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.outgoing.0', 'SMTP rechazó la autenticación.')
            ->assertJsonMissingPath('errors.incoming');

        $this->assertSame(0, MailAccount::count());
    }

    public function test_store_validates_account_metadata(): void
    {
        $this->actingAs($this->user())->postJson('/mail/api/accounts', ['name' => '', 'email' => 'not-an-email'] + $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);

        $this->assertSame([], $this->storeCalls);
    }

    public function test_store_validates_connection_settings(): void
    {
        $this->actingAs($this->user())->postJson('/mail/api/accounts', [
            'name' => 'Dev',
            'email' => 'ana@example.com',
            'incoming_driver' => 'pop3',
            'outgoing_driver' => 'smtp',
            'incoming' => [],
            'outgoing' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['incoming_driver']);

        $this->actingAs($this->user('bea@example.com'))->postJson('/mail/api/accounts', [
            'name' => 'Dev',
            'email' => 'bea@example.com',
            'incoming_driver' => 'imap',
            'outgoing_driver' => 'smtp',
            'incoming' => ['port' => 'abc'],
            'outgoing' => ['encryption' => 'tls'],
        ])->assertStatus(422)->assertJsonValidationErrors(['incoming.host', 'incoming.port', 'outgoing.host', 'outgoing.encryption']);

        $this->assertSame([], $this->storeCalls);
    }

    public function test_store_rejects_insecure_certificate_validation_by_default(): void
    {
        $payload = $this->payload();
        $payload['incoming']['validate_cert'] = false;

        $this->actingAs($this->user())->postJson('/mail/api/accounts', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['incoming.validate_cert']);
    }

    public function test_email_must_be_unique_per_user_only(): void
    {
        $user = $this->user();
        $this->account($user);

        $this->actingAs($user)->postJson('/mail/api/accounts', $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors(['email']);

        $other = $this->user('bea@example.com');
        $this->actingAs($other)->postJson('/mail/api/accounts', $this->payload())->assertCreated();
    }

    public function test_update_keeps_stored_password_when_none_is_sent_and_retests(): void
    {
        $user = $this->user();
        $account = $this->account($user);

        $this->actingAs($user)->patchJson("/mail/api/accounts/{$account->id}", [
            'name' => 'Trabajo',
            'color' => '#d93025',
            'incoming' => ['host' => 'imap.nuevo.example.com', 'password' => ''],
        ])->assertOk()
            ->assertJsonPath('name', 'Trabajo')
            ->assertJsonPath('color', '#d93025');

        $account->refresh();
        $this->assertSame('imap.nuevo.example.com', $account->incoming_config['host']);
        $this->assertSame(self::SECRET, $account->incoming_config['password']);
        $this->assertSame(self::SECRET, $this->storeCalls[0][1]['password']);
        $this->assertCount(1, $this->senderCalls);
    }

    public function test_update_with_new_password_replaces_it(): void
    {
        $user = $this->user();
        $account = $this->account($user);

        $this->actingAs($user)->patchJson("/mail/api/accounts/{$account->id}", [
            'incoming' => ['password' => 'new-password'],
            'outgoing' => ['password' => 'new-password'],
        ])->assertOk();

        $account->refresh();
        $this->assertSame('new-password', $account->incoming_config['password']);
        $this->assertSame('new-password', $account->outgoing_config['password']);
    }

    public function test_update_with_only_metadata_does_not_touch_remote_servers(): void
    {
        $user = $this->user();
        $account = $this->account($user);

        $this->actingAs($user)->patchJson("/mail/api/accounts/{$account->id}", ['name' => 'Otro'])->assertOk();

        $this->assertSame([], $this->storeCalls);
        $this->assertSame('Otro', $account->refresh()->name);
    }

    public function test_failed_retest_on_update_keeps_the_account_unchanged(): void
    {
        $user = $this->user();
        $account = $this->account($user);
        $this->incomingFailure = ConnectionFailed::because('Contraseña incorrecta.');

        $this->actingAs($user)->patchJson("/mail/api/accounts/{$account->id}", [
            'name' => 'Cambiado',
            'incoming' => ['password' => 'mala'],
        ])->assertStatus(422)->assertJsonPath('errors.incoming.0', 'Contraseña incorrecta.');

        $account->refresh();
        $this->assertSame(self::SECRET, $account->incoming_config['password']);
        $this->assertNotSame('Cambiado', $account->name);
    }

    public function test_test_endpoint_can_reuse_stored_password_of_an_existing_account(): void
    {
        $user = $this->user();
        $account = $this->account($user);

        $this->actingAs($user)->postJson('/mail/api/accounts/test', [
            'account_id' => $account->id,
            'incoming' => ['host' => 'otro.example.com'],
        ])->assertOk();

        $this->assertSame(self::SECRET, $this->storeCalls[0][1]['password']);
    }

    public function test_destroy_deletes_own_account(): void
    {
        $user = $this->user();
        $account = $this->account($user);

        $this->actingAs($user)->deleteJson("/mail/api/accounts/{$account->id}")->assertNoContent();

        $this->assertModelMissing($account);
    }

    public function test_other_users_cannot_touch_my_accounts(): void
    {
        $owner = $this->user();
        $account = $this->account($owner);
        $intruder = $this->user('bea@example.com');

        $this->actingAs($intruder)->patchJson("/mail/api/accounts/{$account->id}", ['name' => 'Hack'])->assertForbidden();
        $this->actingAs($intruder)->deleteJson("/mail/api/accounts/{$account->id}")->assertForbidden();
        $this->actingAs($intruder)->postJson('/mail/api/accounts/test', ['account_id' => $account->id])->assertForbidden();

        $this->assertSame([], $this->actingAs($intruder)->getJson('/mail/api/accounts')->json());
        $this->actingAs($intruder)->get('/mail/settings/accounts')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('accounts', 0));

        $account->refresh();
        $this->assertNotSame('Hack', $account->name);
        $this->assertModelExists($account);
    }

    public function test_non_admins_cannot_add_external_accounts_or_see_presets(): void
    {
        $user = $this->user('pepe@example.com', admin: false);

        $this->actingAs($user)->getJson('/mail/api/providers')->assertOk()->assertExactJson([]);
        $this->actingAs($user)->postJson('/mail/api/accounts', [
            'name' => 'Gmail', 'email' => 'pepe@gmail.com',
            'incoming_driver' => 'imap', 'incoming' => ['host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl', 'username' => 'pepe@gmail.com', 'password' => 'x'],
            'outgoing_driver' => 'smtp', 'outgoing' => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl', 'username' => 'pepe@gmail.com', 'password' => 'x'],
        ])->assertForbidden();

        $this->assertSame(0, MailAccount::count());
    }

    public function test_missing_account_is_404(): void
    {
        $this->actingAs($this->user())->deleteJson('/mail/api/accounts/999')->assertNotFound();
    }

    /** Adding accounts is an admin feature (mailbox users get theirs at sign-in). */
    private function user(string $email = 'ana@example.com', bool $admin = true): User
    {
        $user = User::create(['name' => 'Ana', 'email' => $email, 'password' => 'secret-password', 'is_active' => true]);
        if ($admin) {
            $user->assignRole(User::ROLE_ADMIN);
        }

        return $user;
    }

    private function account(User $user): MailAccount
    {
        $account = new MailAccount([
            'name' => 'Principal',
            'email' => 'ana@example.com',
            'incoming_driver' => 'imap',
            'incoming_config' => $this->payload()['incoming'],
            'outgoing_driver' => 'smtp',
            'outgoing_config' => $this->payload()['outgoing'],
            'color' => '#0b57d0',
        ]);
        $account->user_id = $user->id;
        $account->save();

        return $account;
    }

    private function payload(): array
    {
        return [
            'name' => 'Principal',
            'email' => 'ana@example.com',
            'color' => '#0b57d0',
            'incoming_driver' => 'imap',
            'incoming' => [
                'host' => 'imap.example.com', 'port' => 993, 'encryption' => 'ssl',
                'username' => 'ana@example.com', 'password' => self::SECRET, 'validate_cert' => true,
            ],
            'outgoing_driver' => 'smtp',
            'outgoing' => [
                'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls',
                'username' => 'ana@example.com', 'password' => self::SECRET, 'validate_cert' => true,
            ],
        ];
    }
}
