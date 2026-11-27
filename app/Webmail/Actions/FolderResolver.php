<?php

namespace App\Webmail\Actions;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;

/**
 * Finds the folder that plays a role (archive, trash, sent...) for an account,
 * creating it on the server and in the cache when the account has none.
 */
class FolderResolver
{
    private const DEFAULT_NAMES = [
        'sent' => 'Sent',
        'drafts' => 'Drafts',
        'trash' => 'Trash',
        'junk' => 'Junk',
        'archive' => 'Archive',
    ];

    /** @throws ConnectionFailed */
    public function ensure(MailAccount $account, MailStore $store, FolderRole $role): MailFolder
    {
        $cached = $account->folders()->where('role', $role->value)->first();
        if ($cached) {
            return $cached;
        }

        // The sync may not have run yet: look at the server before creating.
        foreach ($store->folders() as $info) {
            if ($info->role === $role && $info->selectable()) {
                return $this->remember($account, $info);
            }
        }

        $name = self::DEFAULT_NAMES[$role->value]
            ?? throw ApiException::rejected("No se puede crear automáticamente la carpeta «{$role->value}».");

        $existing = $account->folders()->where('path', $name)->first();
        if ($existing) {
            $existing->update(['role' => $role]);

            return $existing;
        }

        $store->createFolder($name);

        return $account->folders()->create([
            'path' => $name,
            'name' => $name,
            'role' => $role,
        ]);
    }

    private function remember(MailAccount $account, FolderInfo $info): MailFolder
    {
        $folder = $account->folders()->firstOrNew(['path' => $info->path]);
        $folder->fill([
            'name' => $info->name,
            'delimiter' => $info->delimiter,
            'role' => $info->role,
        ])->save();

        return $folder;
    }
}
