<?php

namespace App\Console\Commands;

use App\Models\MailAccount;
use App\Webmail\Sync\AccountSynchronizer;
use App\Webmail\Sync\SyncAccount;
use Illuminate\Console\Command;

class SyncWebmail extends Command
{
    protected $signature = 'webmail:sync {account? : Mail account id (all accounts when omitted)} {--now : Run inline instead of dispatching jobs}';

    protected $description = 'Synchronise webmail account caches with their remote mail servers';

    public function handle(AccountSynchronizer $synchronizer): int
    {
        $accounts = MailAccount::query()
            ->when($this->argument('account'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        if ($accounts->isEmpty()) {
            $this->warn('No matching mail accounts.');

            return self::SUCCESS;
        }

        foreach ($accounts as $account) {
            if (! $this->option('now')) {
                SyncAccount::dispatch($account);

                continue;
            }

            $result = $synchronizer->sync($account);
            $this->line("#{$account->id} {$account->email}: {$result->value}".($account->last_error ? " ({$account->last_error})" : ''));
        }

        return self::SUCCESS;
    }
}
