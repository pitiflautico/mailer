<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Command;

class MakeAdmin extends Command
{
    protected $signature = 'mailcore:make-admin {email} {--super : Grant super_admin instead of admin}';

    protected $description = 'Grant an existing user access to the /admin panel (run once after deploying roles)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('User not found: '.$this->argument('email'));

            return Command::FAILURE;
        }

        $this->callSilent('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);

        $role = $this->option('super') ? User::ROLE_SUPER_ADMIN : User::ROLE_ADMIN;
        $user->assignRole($role);

        $this->info("{$user->email} now has the '{$role}' role.");

        return Command::SUCCESS;
    }
}
