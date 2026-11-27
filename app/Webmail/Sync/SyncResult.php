<?php

namespace App\Webmail\Sync;

enum SyncResult: string
{
    case Synced = 'synced';
    case Failed = 'failed';
    /** Another sync of the same account is already running. */
    case Busy = 'busy';
}
