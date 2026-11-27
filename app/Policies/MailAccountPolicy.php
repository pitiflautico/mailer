<?php

namespace App\Policies;

use App\Models\MailAccount;
use App\Models\User;

class MailAccountPolicy
{
    public function view(User $user, MailAccount $account): bool
    {
        return $account->user_id === $user->id;
    }

    public function update(User $user, MailAccount $account): bool
    {
        return $this->view($user, $account);
    }

    public function delete(User $user, MailAccount $account): bool
    {
        return $this->view($user, $account);
    }
}
