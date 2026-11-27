<?php

namespace App\Webmail\Data;

final readonly class AttachmentInfo
{
    public function __construct(
        public int $index,
        public string $filename,
        public string $contentType,
        public int $size,
        public ?string $contentId,
        public bool $inline,
    ) {}
}
