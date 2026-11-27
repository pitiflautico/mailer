<?php

namespace App\Webmail\Sync;

use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\MessageSummary;
use Illuminate\Support\Facades\DB;

/**
 * Brings one cached folder up to date with the server.
 *
 * Messages are keyed by (UIDVALIDITY, folder, UID). Without CONDSTORE in the
 * MailStore contract, changes and deletions are found by re-reading the flags
 * of a window of the newest cached messages on every pass.
 *
 * First sync: only roughly the newest `sync.initial_messages` messages are
 * downloaded (start UID = UIDNEXT - 1 - N). Older mail stays on the server;
 * a backfill for it is not implemented yet. UIDs can be sparse, so the cache
 * may end up with fewer than N messages.
 */
class FolderSynchronizer
{
    public function __construct(private readonly ThreadResolver $threads) {}

    public function sync(MailFolder $folder, MailStore $store): void
    {
        $status = $store->folderStatus($folder->path);

        if ($folder->uid_validity !== 0 && $folder->uid_validity !== $status->uidValidity) {
            // Server renumbered the mailbox: every cached UID is meaningless.
            $folder->messages()->delete();
            $folder->last_synced_uid = 0;
        }

        $folder->uid_validity = $status->uidValidity;

        $this->pullNewMessages($folder, $store, $status->uidNext);
        $this->reconcileWindow($folder, $store, $status->messages);

        $folder->forceFill([
            'uid_next' => $status->uidNext,
            'total_count' => $status->messages,
            'unseen_count' => $status->unseen,
            'synced_at' => now(),
        ])->save();

        $this->fillSnippets($folder, $store);
    }

    private function pullNewMessages(MailFolder $folder, MailStore $store, int $uidNext): void
    {
        $batch = max(1, (int) config('webmail.sync.batch_size', 200));
        $after = $folder->last_synced_uid;

        if ($after === 0 && ! $folder->messages()->exists()) {
            $after = max(0, $uidNext - 1 - (int) config('webmail.sync.initial_messages', 500));
        }

        do {
            $summaries = $store->summariesAfter($folder->path, $after, $batch);

            DB::transaction(function () use ($summaries, $folder) {
                foreach ($summaries as $summary) {
                    $this->store($folder, $summary);
                }
            });

            foreach ($summaries as $summary) {
                $after = max($after, $summary->uid);
            }

            $folder->last_synced_uid = $after;
            $folder->save();
        } while (count($summaries) === $batch);

        // Drained: everything below UIDNEXT has been seen, even if sparse.
        $folder->last_synced_uid = max($after, $uidNext - 1);
        $folder->save();
    }

    private function store(MailFolder $folder, MessageSummary $summary): void
    {
        $message = MailMessage::query()
            ->where('mail_folder_id', $folder->id)
            ->where('uid', $summary->uid)
            ->first() ?? new MailMessage;

        $message->forceFill([
            'mail_account_id' => $folder->mail_account_id,
            'mail_folder_id' => $folder->id,
            'uid' => $summary->uid,
            'message_id' => $summary->messageId ? mb_substr($summary->messageId, 0, 512) : null,
            'in_reply_to' => $summary->inReplyTo ? mb_substr($summary->inReplyTo, 0, 512) : null,
            'references' => $summary->references,
            'thread_key' => $this->threads->resolve($folder->mail_account_id, $folder->id, $summary),
            'subject' => mb_substr($summary->subject, 0, 998),
            'from_email' => $summary->from ? mb_substr($summary->from->email, 0, 320) : null,
            'from_name' => $summary->from ? mb_substr($summary->from->name, 0, 255) : null,
            'to' => array_map(fn ($a) => $a->toArray(), $summary->to),
            'cc' => array_map(fn ($a) => $a->toArray(), $summary->cc),
            'date' => $summary->date ?? now(),
            'has_attachments' => $summary->hasAttachments,
            'size' => $summary->size,
            ...$this->flagColumns($summary->flags),
        ])->save();
    }

    /** @return array<string, mixed> */
    private function flagColumns(array $flags): array
    {
        $lower = array_map('strtolower', $flags);

        return [
            'flags' => array_values($flags),
            'is_seen' => in_array('\\seen', $lower, true),
            'is_flagged' => in_array('\\flagged', $lower, true),
            'is_answered' => in_array('\\answered', $lower, true),
            'is_draft' => in_array('\\draft', $lower, true),
        ];
    }

    /** Refreshes flags and drops rows that were expunged on the server. */
    private function reconcileWindow(MailFolder $folder, MailStore $store, int $remoteCount): void
    {
        $cachedCount = $folder->messages()->count();

        if ($cachedCount === 0) {
            return;
        }

        $query = $folder->messages()->select(['id', 'uid', 'flags'])->orderByDesc('uid');

        // More cached than the server has: something older than the window
        // vanished, so check everything this once.
        if ($cachedCount <= $remoteCount) {
            $query->limit(max(1, (int) config('webmail.sync.flag_window', 300)));
        }

        $rows = $query->get();
        $remote = $store->flags($folder->path, (int) $rows->last()->uid, (int) $rows->first()->uid);

        $gone = [];

        foreach ($rows as $row) {
            if (! array_key_exists($row->uid, $remote)) {
                $gone[] = $row->id;

                continue;
            }

            if ($this->normalised($remote[$row->uid]) !== $this->normalised($row->flags ?? [])) {
                $row->forceFill($this->flagColumns($remote[$row->uid]))->save();
            }
        }

        foreach (array_chunk($gone, 500) as $ids) {
            MailMessage::query()->whereIn('id', $ids)->delete();
        }
    }

    /** @param list<string> $flags */
    private function normalised(array $flags): array
    {
        $flags = array_map('strtolower', $flags);
        sort($flags);

        return $flags;
    }

    /**
     * Previews need the body, which the list fetch does not download. Fetch a
     * bounded number of small bodies per pass (newest first); the rest get
     * their snippet when the message is opened.
     */
    private function fillSnippets(MailFolder $folder, MailStore $store): void
    {
        $budget = (int) config('webmail.sync.snippets_per_pass', 20);

        if ($budget <= 0) {
            return;
        }

        $rows = $folder->messages()
            ->whereNull('snippet')
            ->where('size', '<=', (int) config('webmail.sync.snippet_max_size', 262144))
            ->orderByDesc('date')
            ->limit($budget)
            ->get(['id', 'uid']);

        foreach ($rows as $row) {
            $content = $store->message($folder->path, $row->uid);

            if ($content === null) {
                continue; // expunged meanwhile; the next flag pass removes the row
            }

            $row->forceFill(['snippet' => Snippet::from($content->text, $content->html)])->save();
        }
    }
}
