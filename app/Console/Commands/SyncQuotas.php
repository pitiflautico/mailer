<?php

namespace App\Console\Commands;

use App\Models\Mailbox;
use App\Services\Quota\QuotaSynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncQuotas extends Command
{
    protected $signature = 'mailcore:sync-quotas {email? : Only sync this mailbox}';

    protected $description = 'Update mailboxes.used_mb from the mail server (doveadm quota get)';

    public function handle(QuotaSynchronizer $synchronizer): int
    {
        $query = Mailbox::query()->where('is_active', true);

        if ($email = $this->argument('email')) {
            $query->where('email', $email);
        }

        $updated = $skipped = $failed = 0;

        $query->orderBy('id')->each(function (Mailbox $mailbox) use ($synchronizer, &$updated, &$skipped, &$failed) {
            try {
                if ($synchronizer->sync($mailbox) === null) {
                    $skipped++;
                    $this->line("skipped {$mailbox->email}: no quota data");
                } else {
                    $updated++;
                }
            } catch (\Throwable $e) {
                // One bad mailbox must never abort the rest.
                $failed++;
                Log::warning("Quota sync failed for {$mailbox->email}: {$e->getMessage()}");
                $this->error("failed {$mailbox->email}: {$e->getMessage()}");
            }
        });

        $this->info("Quota sync done: {$updated} updated, {$skipped} skipped, {$failed} failed.");

        return $failed > 0 && $updated === 0 && $skipped === 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
