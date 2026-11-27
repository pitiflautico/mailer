<?php

namespace Database\Factories;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Webmail\Data\FolderRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MailFolder> */
class MailFolderFactory extends Factory
{
    protected $model = MailFolder::class;

    public function definition(): array
    {
        $name = fake()->unique()->word();

        return [
            'mail_account_id' => MailAccount::factory(),
            'path' => $name,
            'name' => $name,
            'delimiter' => '/',
            'role' => null,
            'uid_validity' => 1,
            'uid_next' => 1,
            'last_synced_uid' => 0,
            'total_count' => 0,
            'unseen_count' => 0,
        ];
    }

    public function role(FolderRole $role, ?string $path = null): static
    {
        $path ??= $role === FolderRole::Inbox ? 'INBOX' : ucfirst($role->value);

        return $this->state(['role' => $role, 'path' => $path, 'name' => $path]);
    }
}
