<?php

namespace Tests\Support;

use App\Models\MailAccount;
use App\Models\User;
use App\Webmail\MailConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Users, accounts and a MailConnector that hands out a FakeMailStore. */
abstract class WebmailTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeMailStore $remote;

    protected function setUp(): void
    {
        parent::setUp();

        $this->remote = new FakeMailStore;
        $this->useStore($this->remote);
    }

    protected function useStore(FakeMailStore $store): void
    {
        $this->mock(MailConnector::class, fn ($mock) => $mock->shouldReceive('store')->andReturn($store));
    }

    protected function makeUser(string $email = 'ana@example.com'): User
    {
        return User::create(['name' => 'Ana', 'email' => $email, 'password' => 'secret-password', 'is_active' => true]);
    }

    protected function makeAccount(?User $user = null, string $email = 'ana@local.test'): MailAccount
    {
        $account = new MailAccount([
            'name' => 'Ana',
            'email' => $email,
            'incoming_driver' => 'imap',
            'incoming_config' => ['host' => 'imap.example.com', 'username' => $email, 'password' => 'x'],
            'outgoing_driver' => 'smtp',
            'outgoing_config' => ['host' => 'smtp.example.com'],
        ]);
        $account->user_id = ($user ?? $this->makeUser())->id;
        $account->save();

        return $account;
    }
}
