<?php

namespace App\Webmail\Compose;

use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Http\UploadedFile;

/** Validated input of a compose/draft request. */
final readonly class ComposeData
{
    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<UploadedFile>  $uploads
     */
    public function __construct(
        public MailAccount $account,
        public string $mode,
        public array $to,
        public array $cc,
        public array $bcc,
        public string $subject,
        public string $html,
        public ?MailMessage $source = null,
        public array $uploads = [],
        public bool $includeQuote = true,
        public ?int $draftId = null,
    ) {}

    public function isReply(): bool
    {
        return in_array($this->mode, ['reply', 'reply_all'], true) && $this->source !== null;
    }

    public function isForward(): bool
    {
        return $this->mode === 'forward' && $this->source !== null;
    }
}
