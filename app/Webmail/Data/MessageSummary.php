<?php

namespace App\Webmail\Data;

use Carbon\CarbonImmutable;

/** What the message list needs, without downloading bodies. */
final readonly class MessageSummary
{
    /**
     * @param  list<Address>  $to
     * @param  list<Address>  $cc
     * @param  list<string>  $flags
     * @param  list<string>  $references
     */
    public function __construct(
        public int $uid,
        public ?string $messageId,
        public ?string $inReplyTo,
        public array $references,
        public string $subject,
        public ?Address $from,
        public array $to,
        public array $cc,
        public ?CarbonImmutable $date,
        public array $flags,
        public int $size,
        public bool $hasAttachments,
    ) {}

    public function isSeen(): bool
    {
        return in_array('\\seen', array_map('strtolower', $this->flags), true);
    }

    public function isFlagged(): bool
    {
        return in_array('\\flagged', array_map('strtolower', $this->flags), true);
    }
}
