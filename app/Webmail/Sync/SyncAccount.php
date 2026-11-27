<?php

namespace App\Webmail\Sync;

use App\Models\MailAccount;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncAccount implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $timeout = 300;

    public int $tries = 1;

    /** Seconds the per-account uniqueness lock lasts if the worker dies. */
    public int $uniqueFor = 600;

    public function __construct(public MailAccount $account) {}

    public function uniqueId(): string
    {
        return (string) $this->account->id;
    }

    public function handle(AccountSynchronizer $synchronizer): void
    {
        $synchronizer->sync($this->account);
    }
}
