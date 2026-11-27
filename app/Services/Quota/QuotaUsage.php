<?php

namespace App\Services\Quota;

/**
 * Snapshot of a mailbox's usage as reported by the mail server.
 *
 * A null limit means "unlimited" (doveadm reports it as "-").
 */
final readonly class QuotaUsage
{
    public function __construct(
        public int $usedBytes,
        public ?int $limitBytes,
        public int $messages,
        public ?int $messageLimit = null,
    ) {}

    /** Used space rounded up to whole MiB, so a non-empty mailbox never shows 0. */
    public function usedMb(): int
    {
        return (int) ceil($this->usedBytes / 1048576);
    }
}
