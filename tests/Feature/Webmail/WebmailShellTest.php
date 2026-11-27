<?php

namespace Tests\Feature\Webmail;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class WebmailShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_open_the_webmail(): void
    {
        $this->get('/mail')->assertRedirect('/mail/login');
    }

    public function test_authenticated_user_gets_the_inbox_page(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->get('/mail')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Mail/Inbox')
                ->where('auth.user.email', 'ana@example.com'));
    }

    public function test_user_can_log_in_and_out(): void
    {
        $this->makeUser();

        $this->post('/mail/login', ['email' => 'ana@example.com', 'password' => 'secret-password'])
            ->assertRedirect('/mail');
        $this->assertAuthenticated();

        $this->post('/mail/logout')->assertRedirect('/mail/login');
        $this->assertGuest();
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->makeUser();

        $this->post('/mail/login', ['email' => 'ana@example.com', 'password' => 'nope'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $this->makeUser(isActive: false);

        $this->post('/mail/login', ['email' => 'ana@example.com', 'password' => 'secret-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        $this->makeUser();

        foreach (range(1, 5) as $i) {
            $this->post('/mail/login', ['email' => 'ana@example.com', 'password' => 'nope']);
        }

        $this->post('/mail/login', ['email' => 'ana@example.com', 'password' => 'secret-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    private function makeUser(bool $isActive = true): User
    {
        return User::create([
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'secret-password',
            'is_active' => $isActive,
        ]);
    }
}
