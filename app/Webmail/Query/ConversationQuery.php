<?php

namespace App\Webmail\Query;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Data\FolderRole;
use Carbon\CarbonImmutable;

/**
 * Conversation list over the local cache: constant number of queries
 * regardless of page size (no N+1), served by the (account, thread_key) and
 * (folder, date) indexes.
 *
 * 1. One query picks the page of "latest message of each thread" rows
 *    (NOT EXISTS a newer message of the same thread within the filter),
 *    ordered by (date, id) with a keyset cursor.
 * 2. One query loads the messages of those threads to aggregate counts,
 *    participants, flags and labels.
 */
class ConversationQuery
{
    public const PAGE_SIZE = 50;

    public const VIEWS = ['inbox', 'starred', 'unread', 'sent', 'drafts', 'all', 'spam', 'trash'];

    /**
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function run(User $user, string $view, ?int $accountId, ?int $folderId, ?string $search, ?string $cursor): array
    {
        $folders = MailFolder::query()
            ->whereIn('mail_account_id', MailAccount::query()->where('user_id', $user->id)->select('id'))
            ->when($accountId, fn ($q) => $q->where('mail_account_id', $accountId))
            ->get(['id', 'mail_account_id', 'name', 'role'])
            ->keyBy('id');

        $scope = $this->scope($folders->all(), $view, $folderId);

        if ($scope === []) {
            return ['data' => [], 'next_cursor' => null];
        }

        $latest = MailMessage::query()->from('mail_messages as m')
            ->select(['m.id', 'm.mail_account_id', 'm.mail_folder_id', 'm.thread_key', 'm.subject', 'm.snippet', 'm.date'])
            ->whereIn('m.mail_folder_id', $scope)
            ->tap(fn ($q) => $this->applyView($q, 'm', $view, $folderId))
            ->tap(fn ($q) => $this->applySearch($q, 'm', $search))
            ->whereNotExists(function ($sub) use ($scope, $view, $folderId, $search) {
                $sub->selectRaw('1')->from('mail_messages as n')
                    ->whereColumn('n.mail_account_id', 'm.mail_account_id')
                    ->whereColumn('n.thread_key', 'm.thread_key')
                    ->whereIn('n.mail_folder_id', $scope)
                    ->where(fn ($q) => $this->applyView($q, 'n', $view, $folderId))
                    ->where(fn ($q) => $this->applySearch($q, 'n', $search))
                    ->where(fn ($q) => $q
                        ->whereColumn('n.date', '>', 'm.date')
                        ->orWhere(fn ($q) => $q->whereColumn('n.date', 'm.date')->whereColumn('n.id', '>', 'm.id')));
            })
            ->orderByDesc('m.date')->orderByDesc('m.id');

        if ($position = $this->decodeCursor($cursor)) {
            [$date, $id] = $position;
            $latest->where(fn ($q) => $q
                ->where('m.date', '<', $date)
                ->orWhere(fn ($q) => $q->where('m.date', $date)->where('m.id', '<', $id)));
        }

        $rows = $latest->limit(self::PAGE_SIZE + 1)->get();
        $more = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE)->values();

        return [
            'data' => $this->summarise($rows, $folders->all(), $view),
            'next_cursor' => $more ? $this->encodeCursor($rows->last()) : null,
        ];
    }

    /**
     * Folder ids a view reads from. A user label or explicit folder wins over the view.
     *
     * @param  array<int, MailFolder>  $folders
     * @return list<int>
     */
    private function scope(array $folders, string $view, ?int $folderId): array
    {
        if ($folderId !== null) {
            return isset($folders[$folderId]) ? [$folderId] : [];
        }

        $roles = match ($view) {
            'inbox' => [FolderRole::Inbox],
            'sent' => [FolderRole::Sent],
            'drafts' => [FolderRole::Drafts],
            'spam' => [FolderRole::Junk],
            'trash' => [FolderRole::Trash],
            default => null, // starred, unread, all: everything but spam/trash
        };

        return collect($folders)
            ->filter(fn (MailFolder $f) => $roles !== null
                ? in_array($f->role, $roles, true)
                : ! in_array($f->role, [FolderRole::Junk, FolderRole::Trash], true))
            ->keys()->all();
    }

    private function applyView($query, string $alias, string $view, ?int $folderId): void
    {
        if ($folderId !== null) {
            return;
        }

        match ($view) {
            'starred' => $query->where("{$alias}.is_flagged", true),
            'unread' => $query->where("{$alias}.is_seen", false),
            default => null,
        };
    }

    private function applySearch($query, string $alias, ?string $search): void
    {
        $search = trim((string) $search);

        if ($search === '') {
            return;
        }

        $like = '%'.addcslashes($search, '%_\\').'%';

        $query->where(fn ($q) => $q
            ->whereRaw("{$alias}.subject LIKE ? ESCAPE '\\'", [$like])
            ->orWhereRaw("{$alias}.from_email LIKE ? ESCAPE '\\'", [$like])
            ->orWhereRaw("{$alias}.from_name LIKE ? ESCAPE '\\'", [$like])
            ->orWhereRaw("{$alias}.snippet LIKE ? ESCAPE '\\'", [$like]));
    }

    /**
     * @param  \Illuminate\Support\Collection<int, MailMessage>  $rows
     * @param  array<int, MailFolder>  $folders
     * @return list<array<string, mixed>>
     */
    private function summarise($rows, array $folders, string $view): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        // Aggregates ignore spam/trash unless the user is looking at them.
        $hidden = in_array($view, ['spam', 'trash'], true)
            ? []
            : collect($folders)->filter(fn (MailFolder $f) => in_array($f->role, [FolderRole::Junk, FolderRole::Trash], true))->keys()->all();

        $members = MailMessage::query()
            ->select(['id', 'mail_account_id', 'mail_folder_id', 'thread_key', 'message_id', 'from_email', 'from_name', 'date', 'is_seen', 'is_flagged', 'has_attachments'])
            ->where(function ($q) use ($rows) {
                foreach ($rows->groupBy('mail_account_id') as $account => $group) {
                    $q->orWhere(fn ($q) => $q->where('mail_account_id', $account)
                        ->whereIn('thread_key', $group->pluck('thread_key')->unique()->all()));
                }
            })
            ->when($hidden !== [], fn ($q) => $q->whereNotIn('mail_folder_id', $hidden))
            ->orderBy('date')->orderBy('id')
            ->get()
            ->groupBy(fn (MailMessage $m) => $m->mail_account_id."\0".$m->thread_key);

        return $rows->map(function (MailMessage $row) use ($members, $folders) {
            $thread = $members->get($row->mail_account_id."\0".$row->thread_key, collect([$row]));

            $participants = $thread
                ->filter(fn ($m) => $m->from_email)
                ->unique(fn ($m) => strtolower($m->from_email))
                ->map(fn ($m) => ['email' => $m->from_email, 'name' => (string) $m->from_name])
                ->values()->all();

            $labels = $thread->pluck('mail_folder_id')->unique()
                ->map(fn ($id) => $folders[$id] ?? null)
                ->filter(fn (?MailFolder $f) => $f && $f->role === null)
                ->map(fn (MailFolder $f) => ['folder_id' => $f->id, 'name' => $f->name])
                ->values()->all();

            return [
                'id' => $row->id,
                'account_id' => $row->mail_account_id,
                'folder_id' => $row->mail_folder_id,
                'thread_key' => $row->thread_key,
                'subject' => $row->subject,
                'snippet' => $row->snippet !== '' ? $row->snippet : null,
                'participants' => $participants,
                // Copies of one mail in several folders (Sent + Inbox when writing to
                // yourself, a label's folder) count once, as in Gmail.
                'message_count' => MessageCopies::count($thread),
                // Ids the row's actions apply to: the conversation's messages in the
                // listed folder (archiving from Inbox must not move the Sent copies).
                'message_ids' => $thread->where('mail_folder_id', $row->mail_folder_id)->pluck('id')
                    ->push($row->id)->unique()->sort()->values()->all(),
                'date' => $row->date?->toIso8601String(),
                'is_seen' => $thread->every(fn ($m) => $m->is_seen),
                'is_flagged' => $thread->contains(fn ($m) => $m->is_flagged),
                'has_attachments' => $thread->contains(fn ($m) => $m->has_attachments),
                'labels' => $labels,
            ];
        })->all();
    }

    private function encodeCursor(MailMessage $last): string
    {
        return rtrim(strtr(base64_encode($last->date->format('Y-m-d H:i:s').'|'.$last->id), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: int}|null */
    private function decodeCursor(?string $cursor): ?array
    {
        if (! $cursor) {
            return null;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\|(\d+)$/', $decoded, $m)) {
            return null;
        }

        return [CarbonImmutable::parse($m[1])->format('Y-m-d H:i:s'), (int) $m[2]];
    }
}
