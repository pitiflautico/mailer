<?php

namespace App\Webmail\Actions;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every lookup of webmail data by id goes through here: anything that does not
 * belong to the user is reported as "not found" (404), never as "forbidden",
 * so ids of other users cannot be probed.
 */
class Ownership
{
    public function account(User $user, int $id): MailAccount
    {
        return MailAccount::where('user_id', $user->id)->findOrFail($id);
    }

    public function folder(User $user, int $id): MailFolder
    {
        return MailFolder::with('account')
            ->whereHas('account', fn ($q) => $q->where('user_id', $user->id))
            ->findOrFail($id);
    }

    public function message(User $user, int $id): MailMessage
    {
        return MailMessage::with(['account', 'folder'])
            ->whereHas('account', fn ($q) => $q->where('user_id', $user->id))
            ->findOrFail($id);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, MailMessage> all of them, or 404
     */
    public function messages(User $user, array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        $messages = MailMessage::with(['account', 'folder'])
            ->whereIn('id', $ids)
            ->whereHas('account', fn ($q) => $q->where('user_id', $user->id))
            ->get();

        if ($messages->count() !== count($ids)) {
            abort(404, 'Mensaje no encontrado.');
        }

        return $messages;
    }
}
