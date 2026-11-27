<?php

namespace App\Webmail\Sync;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Synchronises one account: folder list first, then every selectable folder.
 * Never throws for remote problems; they end up in mail_accounts.last_error.
 */
class AccountSynchronizer
{
    public function __construct(
        private readonly MailConnector $connector,
        private readonly FolderSynchronizer $folders,
    ) {}

    public function sync(MailAccount $account): SyncResult
    {
        // The scheduled job and the "sync now" button must never overlap.
        $lock = Cache::lock("webmail:sync:{$account->id}", 600);

        if (! $lock->get()) {
            return SyncResult::Busy;
        }

        try {
            return $this->run($account);
        } finally {
            $lock->release();
        }
    }

    private function run(MailAccount $account): SyncResult
    {
        $errors = [];

        try {
            $store = $this->connector->store($account);
            $remote = array_values(array_filter($store->folders(), fn (FolderInfo $f) => $f->selectable()));
            $cached = $this->syncFolderList($account, $store, $remote);

            foreach ($this->inSyncOrder($cached) as $folder) {
                try {
                    $this->folders->sync($folder, $store);
                } catch (ConnectionFailed $e) {
                    $errors[] = "{$folder->path}: {$e->getMessage()}";
                }
            }
        } catch (ConnectionFailed $e) {
            return $this->fail($account, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->fail($account, 'Error interno al sincronizar la cuenta.');
        }

        if ($errors !== []) {
            return $this->fail($account, implode(' | ', $errors));
        }

        $account->forceFill(['last_synced_at' => now(), 'last_error' => null])->save();

        return SyncResult::Synced;
    }

    private function fail(MailAccount $account, string $message): SyncResult
    {
        $account->forceFill(['last_error' => mb_substr($message, 0, 1000)])->save();

        return SyncResult::Failed;
    }

    /**
     * Creates, updates, renames and deletes mail_folders to mirror the server.
     *
     * @param  list<FolderInfo>  $remote
     * @return list<MailFolder>
     */
    private function syncFolderList(MailAccount $account, MailStore $store, array $remote): array
    {
        $existing = $account->folders()->get()->keyBy('path');
        $remotePaths = array_map(fn (FolderInfo $f) => $f->path, $remote);
        $vanished = $existing->reject(fn (MailFolder $f) => in_array($f->path, $remotePaths, true));
        $created = array_values(array_filter($remote, fn (FolderInfo $f) => ! $existing->has($f->path)));

        // A rename keeps UIDVALIDITY, so a vanished folder and a new one that
        // share it (and are the only such pair) are the same mailbox: keep
        // the cached messages instead of re-downloading them.
        $newValidity = [];
        foreach ($created as $info) {
            try {
                $newValidity[$info->path] = $store->folderStatus($info->path)->uidValidity;
            } catch (ConnectionFailed) {
                // Only an optimisation for rename detection; the folder sync reports the error.
            }
        }

        $renamedTo = [];
        foreach ($vanished as $old) {
            if ($old->uid_validity === 0) {
                continue;
            }
            $sameNew = array_keys(array_filter($newValidity, fn ($v) => $v === $old->uid_validity));
            $sameOld = $vanished->filter(fn (MailFolder $f) => $f->uid_validity === $old->uid_validity);

            if (count($sameNew) === 1 && $sameOld->count() === 1) {
                $renamedTo[$sameNew[0]] = $old;
            }
        }

        foreach ($remote as $info) {
            $folder = $existing->get($info->path) ?? ($renamedTo[$info->path] ?? null) ?? new MailFolder;

            $folder->forceFill([
                'mail_account_id' => $account->id,
                'path' => $info->path,
                'name' => $info->name,
                'delimiter' => $info->delimiter,
                'role' => $info->role?->value,
            ])->save();
        }

        $renamedOldIds = collect($renamedTo)->map->id->all();
        $account->folders()
            ->whereIn('id', $vanished->pluck('id')->diff($renamedOldIds)->all())
            ->delete(); // cascades to the cached messages

        return $account->folders()->get()->all();
    }

    /** Inbox first so new mail shows up before the long tail of other folders. */
    private function inSyncOrder(array $folders): array
    {
        $rank = fn (MailFolder $f) => match ($f->role) {
            FolderRole::Inbox => 0,
            FolderRole::Sent => 1,
            FolderRole::Drafts => 2,
            default => 3,
        };

        usort($folders, fn (MailFolder $a, MailFolder $b) => [$rank($a), $a->path] <=> [$rank($b), $b->path]);

        return $folders;
    }
}
