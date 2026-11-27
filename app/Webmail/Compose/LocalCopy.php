<?php

namespace App\Webmail\Compose;

use App\Models\MailFolder;
use App\Models\MailMessage;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mime\Email;

/**
 * Caches a message the webmail itself just appended (a draft, or the copy of
 * a sent mail in "Sent"), so it shows up immediately instead of on the next
 * sync. The row is keyed by (folder, uid) like synced rows, so the next sync
 * finds it and only refreshes flags.
 */
class LocalCopy
{
    /** @param list<string> $flags */
    public function remember(MailFolder $folder, int $uid, Email $email, string $raw, ComposeData $data, array $flags): MailMessage
    {
        $messageId = trim($email->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '', '<>');
        $text = HtmlText::toText($data->html);
        $lower = array_map('strtolower', $flags);

        return DB::transaction(function () use ($folder, $uid, $email, $raw, $data, $messageId, $text, $flags, $lower) {
            $row = MailMessage::query()->firstOrNew(['mail_folder_id' => $folder->id, 'uid' => $uid]);
            $isNew = ! $row->exists;

            $row->forceFill([
                'mail_folder_id' => $folder->id,
                'uid' => $uid,
                'mail_account_id' => $folder->mail_account_id,
                'message_id' => $messageId ?: null,
                'in_reply_to' => $data->isReply() ? $data->source->message_id : null,
                'references' => $data->isReply()
                    ? array_values(array_unique([...($data->source->references ?? []), ...array_filter([$data->source->message_id])]))
                    : [],
                'thread_key' => $data->isReply() ? $data->source->thread_key : ($messageId ?: "uid:{$folder->id}:{$uid}"),
                'subject' => (string) $email->getSubject(),
                'from_email' => $data->account->email,
                'from_name' => $data->account->name,
                'to' => $this->addressList($email->getTo()),
                'cc' => $this->addressList($email->getCc()),
                'date' => now(),
                'flags' => $flags,
                'is_seen' => in_array('\\seen', $lower, true),
                'is_draft' => in_array('\\draft', $lower, true),
                'has_attachments' => count($email->getAttachments()) > 0,
                'size' => strlen($raw),
                'snippet' => mb_substr(preg_replace('/\s+/', ' ', $text) ?? '', 0, 200),
            ])->save();

            if ($isNew) {
                $folder->increment('total_count'); // atomic: $folder may be stale
            }

            return $row;
        });
    }

    /** @param array<\Symfony\Component\Mime\Address> $addresses */
    private function addressList(array $addresses): array
    {
        return array_map(fn ($a) => ['email' => $a->getAddress(), 'name' => $a->getName()], $addresses);
    }
}
