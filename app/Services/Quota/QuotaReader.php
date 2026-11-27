<?php

namespace App\Services\Quota;

interface QuotaReader
{
    /**
     * Current usage for a mailbox.
     *
     * Returns null when the server has no data for it (unknown user, or no
     * quota backend available). Throws QuotaReadException when the lookup
     * itself fails (binary missing, timeout, permission error, corrupt output).
     */
    public function usageFor(string $email): ?QuotaUsage;
}
