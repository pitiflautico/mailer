<?php

namespace App\Webmail\Sync;

use App\Models\MailMessage;
use App\Webmail\Data\MessageSummary;

/**
 * Simplified JWZ threading. The conversation key is the root Message-ID:
 * first entry of References, else In-Reply-To, else the message's own id,
 * else a per-message fallback. Threads span folders of the same account
 * (Inbox + Sent), and a late-arriving parent joins the thread of the
 * children that were cached before it.
 */
class ThreadResolver
{
    private const MAX_KEY = 512;

    /**
     * Resolves the key for $summary and re-keys earlier rows that used the
     * message's own id as their root, so both sides end up in one thread.
     */
    public function resolve(int $accountId, int $folderId, MessageSummary $summary): string
    {
        $explicitRoot = $summary->references[0] ?? $summary->inReplyTo ?? null;
        $id = $summary->messageId;

        if ($explicitRoot !== null) {
            $key = $this->clip($explicitRoot);
            $this->adopt($accountId, $id, $key);

            return $key;
        }

        if ($id === null) {
            return "uid:{$folderId}:{$summary->uid}";
        }

        // Root of its own thread, unless children were cached before it and
        // already live under another root (they list this id in References).
        $existing = MailMessage::query()
            ->where('mail_account_id', $accountId)
            ->where('thread_key', '!=', $this->clip($id))
            ->whereJsonContains('references', $id)
            ->value('thread_key');

        $key = $existing ?? $this->clip($id);
        $this->adopt($accountId, $id, $key);

        return $key;
    }

    /** Rows rooted at $id (children that arrived first) move to $key. */
    private function adopt(int $accountId, ?string $id, string $key): void
    {
        if ($id === null || $this->clip($id) === $key) {
            return;
        }

        MailMessage::query()
            ->where('mail_account_id', $accountId)
            ->where('thread_key', $this->clip($id))
            ->update(['thread_key' => $key]);
    }

    private function clip(string $value): string
    {
        return mb_substr($value, 0, self::MAX_KEY);
    }
}
