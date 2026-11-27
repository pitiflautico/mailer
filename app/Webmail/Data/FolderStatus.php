<?php

namespace App\Webmail\Data;

final readonly class FolderStatus
{
    public function __construct(
        public int $messages,
        public int $unseen,
        public int $uidNext,
        public int $uidValidity,
    ) {}
}
