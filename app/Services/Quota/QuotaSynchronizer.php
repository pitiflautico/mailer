<?php

namespace App\Services\Quota;

use App\Models\Mailbox;

class QuotaSynchronizer
{
    public function __construct(private readonly QuotaReader $reader) {}

    /**
     * Refresh mailboxes.used_mb from the mail server.
     *
     * @return QuotaUsage|null the usage written, or null when the server had no data (nothing changed)
     *
     * @throws QuotaReadException
     */
    public function sync(Mailbox $mailbox): ?QuotaUsage
    {
        $usage = $this->reader->usageFor($mailbox->email);

        if ($usage === null) {
            return null;
        }

        // Query-builder update: no model events (the observer touches mail dirs).
        Mailbox::whereKey($mailbox->getKey())->update(['used_mb' => $usage->usedMb()]);
        $mailbox->used_mb = $usage->usedMb();
        $mailbox->syncOriginalAttribute('used_mb');

        return $usage;
    }
}
