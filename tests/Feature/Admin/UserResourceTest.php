<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\MailboxResource\Pages\ListMailboxes;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Quota\QuotaReader;
use App\Services\Quota\QuotaReadException;
use App\Services\Quota\QuotaUsage;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserResourceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->admin = $this->makeUser('admin@example.com', 'admin');
        $this->actingAs($this->admin);
    }

    private function makeUser(string $email, ?string $role = null): User
    {
        $u = User::create(['name' => 'N', 'email' => $email, 'password' => 'secret-password', 'is_active' => true]);
        if ($role) {
            $u->assignRole($role);
        }

        return $u;
    }

    public function test_lists_users(): void
    {
        $other = $this->makeUser('mail@example.com');

        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$this->admin, $other]);
    }

    public function test_creates_a_user_with_role(): void
    {
        $adminRole = Role::findByName('admin');

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Nuevo',
                'email' => 'nuevo@example.com',
                'password' => 'long-password-1',
                'is_active' => true,
                'roles' => [$adminRole->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $u = User::where('email', 'nuevo@example.com')->firstOrFail();
        $this->assertTrue($u->hasRole('admin'));
        $this->assertTrue(Hash::check('long-password-1', $u->password));
    }

    public function test_edits_another_user(): void
    {
        $u = $this->makeUser('mail@example.com');

        Livewire::test(EditUser::class, ['record' => $u->getKey()])
            ->fillForm(['name' => 'Renombrado', 'is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Renombrado', $u->fresh()->name);
        $this->assertFalse($u->fresh()->is_active);
    }

    public function test_reset_password_action(): void
    {
        $u = $this->makeUser('mail@example.com');

        Livewire::test(ListUsers::class)
            ->callTableAction('reset_password', $u, data: [
                'password' => 'brand-new-pass',
                'password_confirmation' => 'brand-new-pass',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue(Hash::check('brand-new-pass', $u->fresh()->password));
    }

    public function test_deactivate_action_on_other_user(): void
    {
        $u = $this->makeUser('mail@example.com');

        Livewire::test(ListUsers::class)->callTableAction('deactivate', $u);

        $this->assertFalse($u->fresh()->is_active);
    }

    public function test_admin_cannot_deactivate_self_from_table(): void
    {
        Livewire::test(ListUsers::class)->callTableAction('deactivate', $this->admin);

        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_admin_cannot_remove_own_admin_role(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->admin->getKey()])
            ->fillForm(['roles' => []])
            ->call('save');

        $this->assertTrue($this->admin->fresh()->hasRole('admin'));
    }

    public function test_admin_cannot_deactivate_self_from_edit_form(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->admin->getKey()])
            ->fillForm(['is_active' => false])
            ->call('save');

        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_admin_can_edit_own_name_keeping_role(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->admin->getKey()])
            ->fillForm(['name' => 'Yo mismo'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Yo mismo', $this->admin->fresh()->name);
        $this->assertTrue($this->admin->fresh()->hasRole('admin'));
    }

    public function test_admin_can_demote_another_admin(): void
    {
        $other = $this->makeUser('other@example.com', 'admin');

        Livewire::test(EditUser::class, ['record' => $other->getKey()])
            ->fillForm(['roles' => []])
            ->call('save');

        $this->assertFalse($other->fresh()->hasRole('admin'));
    }

    public function test_edit_page_shows_mail_accounts_without_credentials(): void
    {
        $u = $this->makeUser('mail@example.com');
        $u->mailAccounts()->create([
            'name' => 'Trabajo',
            'email' => 'w@gmail.com',
            'incoming_driver' => 'imap',
            'incoming_config' => ['host' => 'imap.gmail.com', 'password' => 'SUPERSECRET'],
            'outgoing_driver' => 'smtp',
            'outgoing_config' => ['password' => 'SUPERSECRET'],
        ]);

        Livewire::test(EditUser::class, ['record' => $u->getKey()])
            ->assertSee('Trabajo')
            ->assertSee('w@gmail.com')
            ->assertDontSee('SUPERSECRET');
    }

    public function test_mailbox_refresh_quota_action_updates_usage(): void
    {
        $domain = Domain::create(['name' => 'local.test', 'is_active' => true]);
        $mb = Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id, 'local_part' => 'ana', 'email' => 'ana@local.test',
            'password' => 'password123', 'quota_mb' => 100, 'used_mb' => 0,
        ]));
        $this->app->instance(QuotaReader::class, new class implements QuotaReader
        {
            public function usageFor(string $email): ?QuotaUsage
            {
                return new QuotaUsage(12 * 1048576, 100 * 1048576, 4);
            }
        });

        Livewire::test(ListMailboxes::class)
            ->assertCanSeeTableRecords([$mb])
            ->callTableAction('refresh_quota', $mb);

        $this->assertSame(12, $mb->fresh()->used_mb);
    }

    public function test_mailbox_refresh_quota_handles_permission_errors(): void
    {
        $domain = Domain::create(['name' => 'local.test', 'is_active' => true]);
        $mb = Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id, 'local_part' => 'ana', 'email' => 'ana@local.test',
            'password' => 'password123', 'quota_mb' => 100, 'used_mb' => 3,
        ]));
        $this->app->instance(QuotaReader::class, new class implements QuotaReader
        {
            public function usageFor(string $email): ?QuotaUsage
            {
                throw new QuotaReadException('permission denied');
            }
        });

        Livewire::test(ListMailboxes::class)->callTableAction('refresh_quota', $mb);

        $this->assertSame(3, $mb->fresh()->used_mb);
    }
}
