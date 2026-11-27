<?php

namespace App\Webmail\Actions;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Applies a bulk action to cached messages: first on the remote server (one
 * call per account+folder group), then on the cache.
 *
 * Cache policy after the remote call succeeds:
 *  - flag actions (read/unread/star/unstar) update flags and booleans in place;
 *  - move/archive/trash/spam/not_spam: the message gets a NEW UID in the target
 *    folder and we cannot know it, so the cached row is deleted (the next sync
 *    brings it back under its new UID) and the folder counters are adjusted;
 *  - delete_forever / unlabel: the row is deleted;
 *  - label (copy): the cache is untouched, the sync will discover the copy.
 * If the remote call fails nothing is changed for that group (and processing
 * stops: groups already done stay done, because the server already did them).
 */
class MessageActionService
{
    public const ACTIONS = [
        'read', 'unread', 'star', 'unstar', 'archive', 'trash', 'spam', 'not_spam',
        'delete_forever', 'move', 'label', 'unlabel',
    ];

    /** @var array<int, MailStore> */
    private array $stores = [];

    public function __construct(
        private readonly MailConnector $connector,
        private readonly FolderResolver $resolver,
        private readonly Ownership $ownership,
    ) {}

    /**
     * @param  list<int>  $ids
     * @return int number of messages affected
     */
    public function handle(User $user, array $ids, string $action, ?int $targetFolderId = null): int
    {
        $this->stores = [];
        $messages = $this->ownership->messages($user, $ids);
        $target = $this->resolveTarget($user, $messages, $action, $targetFolderId);
        $this->assertAllowed($messages, $action);

        $affected = 0;
        foreach ($messages->groupBy('mail_folder_id') as $group) {
            /** @var Collection<int, MailMessage> $group */
            /** @var MailFolder $folder */
            $folder = $group->first()->folder;
            $account = $group->first()->account;

            try {
                $affected += $this->applyToGroup($action, $account, $folder, $group, $target);
            } catch (ConnectionFailed $e) {
                throw ApiException::remote($e);
            }
        }

        return $affected;
    }

    /** Validates the explicit target folder (move/label/unlabel). */
    private function resolveTarget(User $user, Collection $messages, string $action, ?int $targetFolderId): ?MailFolder
    {
        if (! in_array($action, ['move', 'label', 'unlabel'], true)) {
            return null;
        }

        if ($targetFolderId === null) {
            throw ApiException::rejected('Falta la carpeta de destino.');
        }

        $target = $this->ownership->folder($user, $targetFolderId);

        if ($messages->contains(fn (MailMessage $m) => $m->mail_account_id !== $target->mail_account_id)) {
            throw ApiException::rejected('La carpeta de destino pertenece a otra cuenta.');
        }

        if ($action !== 'move' && ! $target->isLabel()) {
            throw ApiException::rejected('Solo se pueden aplicar etiquetas, no carpetas del sistema.');
        }

        return $target;
    }

    private function assertAllowed(Collection $messages, string $action): void
    {
        if ($action === 'delete_forever'
            && $messages->contains(fn (MailMessage $m) => ! in_array($m->folder->role, [FolderRole::Trash, FolderRole::Junk], true))) {
            throw ApiException::rejected('Solo se puede eliminar definitivamente desde la papelera o el spam.');
        }

        if ($action === 'unlabel' && $messages->contains(fn (MailMessage $m) => $m->message_id === null)) {
            throw ApiException::rejected('No se puede quitar la etiqueta de un mensaje sin Message-ID.');
        }
    }

    /** @param Collection<int, MailMessage> $group */
    private function applyToGroup(string $action, MailAccount $account, MailFolder $folder, Collection $group, ?MailFolder $target): int
    {
        $store = $this->store($account);
        $uids = $group->pluck('uid')->map(fn ($u) => (int) $u)->all();

        switch ($action) {
            case 'read':
                $store->addFlags($folder->path, $uids, ['\\Seen']);
                $this->updateFlags($folder, $group, add: ['\\Seen']);
                break;
            case 'unread':
                $store->removeFlags($folder->path, $uids, ['\\Seen']);
                $this->updateFlags($folder, $group, remove: ['\\Seen']);
                break;
            case 'star':
                $store->addFlags($folder->path, $uids, ['\\Flagged']);
                $this->updateFlags($folder, $group, add: ['\\Flagged']);
                break;
            case 'unstar':
                $store->removeFlags($folder->path, $uids, ['\\Flagged']);
                $this->updateFlags($folder, $group, remove: ['\\Flagged']);
                break;
            case 'archive':
            case 'trash':
            case 'spam':
            case 'not_spam':
            case 'move':
                $destination = $target ?? $this->resolver->ensure($account, $store, match ($action) {
                    'archive' => FolderRole::Archive,
                    'trash' => FolderRole::Trash,
                    'spam' => FolderRole::Junk,
                    'not_spam' => FolderRole::Inbox,
                });
                if ($destination->id === $folder->id) {
                    return 0;
                }
                $store->move($folder->path, $uids, $destination->path);
                $this->afterMove($folder, $destination, $group);
                break;
            case 'delete_forever':
                $store->expunge($folder->path, $uids);
                $this->afterRemoval($folder, $group);
                break;
            case 'label':
                $store->copy($folder->path, $uids, $target->path);
                break;
            case 'unlabel':
                $this->unlabel($account, $store, $target, $group);
                break;
        }

        return $group->count();
    }

    /** Removes the copies (matched by Message-ID) that live in a label folder. */
    private function unlabel(MailAccount $account, MailStore $store, MailFolder $label, Collection $group): void
    {
        $copies = MailMessage::where('mail_folder_id', $label->id)
            ->whereIn('message_id', $group->pluck('message_id')->unique()->all())
            ->get();

        if ($copies->isEmpty()) {
            throw ApiException::rejected('El mensaje no tiene esa etiqueta (o todavía no se ha sincronizado).');
        }

        $store->expunge($label->path, $copies->pluck('uid')->map(fn ($u) => (int) $u)->all());
        $this->afterRemoval($label, $copies);
    }

    /**
     * @param  Collection<int, MailMessage>  $group
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    private function updateFlags(MailFolder $folder, Collection $group, array $add = [], array $remove = []): void
    {
        $unseenDelta = 0;

        DB::transaction(function () use ($group, $add, $remove, &$unseenDelta) {
            foreach ($group as $message) {
                $wasSeen = $message->is_seen;
                $flags = $message->flags ?? [];
                foreach ($remove as $flag) {
                    $flags = array_filter($flags, fn ($f) => strcasecmp($f, $flag) !== 0);
                }
                foreach ($add as $flag) {
                    if (! in_array(strtolower($flag), array_map('strtolower', $flags), true)) {
                        $flags[] = $flag;
                    }
                }
                $flags = array_values($flags);
                $lower = array_map('strtolower', $flags);

                $message->forceFill([
                    'flags' => $flags,
                    'is_seen' => in_array('\\seen', $lower, true),
                    'is_flagged' => in_array('\\flagged', $lower, true),
                    'is_answered' => in_array('\\answered', $lower, true),
                    'is_draft' => in_array('\\draft', $lower, true),
                ])->save();

                $unseenDelta += ($message->is_seen ? 0 : 1) - ($wasSeen ? 0 : 1);
            }
        });

        $this->bumpCounters($folder, 0, $unseenDelta);
    }

    /** @param Collection<int, MailMessage> $group */
    private function afterMove(MailFolder $from, MailFolder $to, Collection $group): void
    {
        $count = $group->count();
        $unseen = $group->where('is_seen', false)->count();

        DB::transaction(function () use ($from, $to, $group, $count, $unseen) {
            MailMessage::whereIn('id', $group->pluck('id'))->delete();
            $this->bumpCounters($from, -$count, -$unseen);
            $this->bumpCounters($to, $count, $unseen);
        });
    }

    /** @param Collection<int, MailMessage> $rows */
    private function afterRemoval(MailFolder $folder, Collection $rows): void
    {
        $count = $rows->count();
        $unseen = $rows->where('is_seen', false)->count();

        DB::transaction(function () use ($folder, $rows, $count, $unseen) {
            MailMessage::whereIn('id', $rows->pluck('id'))->delete();
            $this->bumpCounters($folder, -$count, -$unseen);
        });
    }

    private function bumpCounters(MailFolder $folder, int $total, int $unseen): void
    {
        if ($total === 0 && $unseen === 0) {
            return;
        }

        $fresh = MailFolder::find($folder->id);
        $fresh?->update([
            'total_count' => max(0, $fresh->total_count + $total),
            'unseen_count' => max(0, $fresh->unseen_count + $unseen),
        ]);
    }

    private function store(MailAccount $account): MailStore
    {
        return $this->stores[$account->id] ??= $this->connector->store($account);
    }
}
