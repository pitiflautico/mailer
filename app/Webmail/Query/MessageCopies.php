<?php

namespace App\Webmail\Query;

use App\Models\MailMessage;
use Illuminate\Support\Collection;

/**
 * IMAP keeps one physical copy per folder: a mail you send to yourself lives
 * in Sent and in Inbox, a labelled mail in Inbox and in the label's folder.
 * Gmail shows one message with several labels, so conversations collapse
 * copies that share a Message-ID.
 */
class MessageCopies
{
    /** Same key for every copy of one message; messages without Message-ID never merge. */
    public static function key(MailMessage $message): string
    {
        return $message->message_id !== null && $message->message_id !== ''
            ? 'mid:'.strtolower($message->message_id)
            : 'row:'.$message->id;
    }

    /**
     * One row per message, in the original order. Among copies, the one in
     * $preferFolderId wins (where the user opened it, so actions act there),
     * then the first one.
     *
     * @param  Collection<int, MailMessage>  $rows
     * @return Collection<int, MailMessage>
     */
    public static function collapse(Collection $rows, ?int $preferFolderId = null): Collection
    {
        $chosen = [];

        foreach ($rows as $row) {
            $key = self::key($row);

            if (! isset($chosen[$key]) || ($preferFolderId !== null && $row->mail_folder_id === $preferFolderId && $chosen[$key]->mail_folder_id !== $preferFolderId)) {
                $chosen[$key] = $row;
            }
        }

        $keep = array_flip(array_map(fn (MailMessage $m) => $m->id, $chosen));

        return $rows->filter(fn (MailMessage $m) => isset($keep[$m->id]))->values();
    }

    /** @param  Collection<int, MailMessage>  $rows */
    public static function count(Collection $rows): int
    {
        return $rows->map(fn (MailMessage $m) => self::key($m))->unique()->count();
    }
}
