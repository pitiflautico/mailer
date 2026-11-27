<?php

namespace App\Webmail\Html;

final readonly class CleanedHtml
{
    public function __construct(
        public string $html,
        public bool $remoteImagesBlocked,
    ) {}
}
