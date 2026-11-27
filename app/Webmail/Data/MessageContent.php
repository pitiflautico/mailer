<?php

namespace App\Webmail\Data;

/** A full message as fetched from the server. HTML is NOT sanitized here. */
final readonly class MessageContent
{
    /** @param list<AttachmentInfo> $attachments */
    public function __construct(
        public MessageSummary $summary,
        public ?string $html,
        public ?string $text,
        public array $attachments,
        public ?Address $replyTo,
    ) {}
}
