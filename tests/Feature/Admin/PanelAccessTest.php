<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
    }

    private function user(?string $role = null, bool $active = true, string $email = 'u@example.com'): User
    {
        $user = User::create([
            'name' => 'U',
            'email' => $email,
            'password' => 'secret-password',
            'is_active' => $active,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    public function test_permission_tables_exist(): void
    {
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_roles_seeder_is_idempotent(): void
    {
        $this->seed(RolesSeeder::class);
        $this->seed(RolesSeeder::class);

        $this->assertSame(2, Role::count());
    }

    public function test_can_access_panel_requires_role_and_active(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($this->user('admin', email: 'a@e.com')->canAccessPanel($panel));
        $this->assertTrue($this->user('super_admin', email: 's@e.com')->canAccessPanel($panel));
        $this->assertFalse($this->user(null, email: 'm@e.com')->canAccessPanel($panel));
        $this->assertFalse($this->user('admin', active: false, email: 'i@e.com')->canAccessPanel($panel));
        $this->assertFalse($this->user('super_admin', active: false, email: 'j@e.com')->canAccessPanel($panel));
    }

    public function test_mail_user_gets_403_on_admin_but_can_use_webmail(): void
    {
        $mailUser = $this->user(null);

        $this->actingAs($mailUser)->get('/admin')->assertForbidden();

        $this->post('/mail/logout');
        $this->post('/mail/login', ['email' => 'u@example.com', 'password' => 'secret-password'])
            ->assertRedirect('/mail');
        $this->assertAuthenticatedAs($mailUser);
    }

    public function test_admin_can_open_the_panel(): void
    {
        $this->actingAs($this->user('admin'))->get('/admin')->assertOk();
    }

    public function test_make_admin_command_grants_the_role(): void
    {
        $user = $this->user(null);

        $this->artisan('mailcore:make-admin', ['email' => $user->email])->assertSuccessful();
        $this->assertTrue($user->fresh()->hasRole('admin'));

        $this->artisan('mailcore:make-admin', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
