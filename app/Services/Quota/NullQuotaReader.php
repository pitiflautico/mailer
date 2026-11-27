<?php

namespace App\Services\Quota;

/** For environments without doveadm (CI, local dev without the quota plugin). */
class NullQuotaReader implements QuotaReader
{
    public function usageFor(string $email): ?QuotaUsage
    {
        return null;
    }
}
