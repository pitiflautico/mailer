<?php

namespace App\Webmail;

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\User;

/**
 * Who may use what in the webmail. Single place for the rules:
 *
 * - Admins (panel roles) may configure any account, including any Nebulio
 *   mailbox through the Dovecot master user.
 * - Mailbox users (signed in with their Nebulio mailbox) only get their own
 *   mailbox, and only while the admin keeps "webmail access" on.
 * - External accounts (IMAP/SMTP/Mailjet) are added by admins only.
 *
 * "mailcore" accounts open mailboxes with the master password, so they are
 * re-checked on every connection: revoking a role or the mailbox's access
 * takes effect immediately.
 */
class WebmailAccess
{
    public const MAILCORE = 'mailcore';

    public function mailboxGrantsAccess(?Mailbox $mailbox): bool
    {
        return $mailbox !== null && $mailbox->is_active && $mailbox->webmail_access;
    }

    /** Whether an authenticated session may keep using the webmail. */
    public function userMayUseWebmail(?User $user): bool
    {
        if ($user === null || ! $user->is_active) {
            return false;
        }

        return $user->mailbox_id === null || $this->mailboxGrantsAccess($this->currentMailbox($user));
    }

    public function canConfigure(?User $user, string $incomingDriver, array $incoming, string $outgoingDriver, array $outgoing): bool
    {
        if (! $this->userMayUseWebmail($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $incomingDriver === self::MAILCORE
            && $outgoingDriver === self::MAILCORE
            && $this->isOwnMailbox($user, $incoming)
            && $this->isOwnMailbox($user, $outgoing);
    }

    public function canConnect(MailAccount $account): bool
    {
        $usesMaster = $account->incoming_driver === self::MAILCORE || $account->outgoing_driver === self::MAILCORE;

        if (! $usesMaster) {
            return true; // the user's own third-party credentials
        }

        return $this->canConfigure(
            $account->user,
            $account->incoming_driver,
            (array) $account->incoming_config,
            $account->outgoing_driver,
            (array) $account->outgoing_config,
        );
    }

    private function isOwnMailbox(User $user, array $config): bool
    {
        return $user->mailbox_id !== null
            && (int) ($config['mailbox_id'] ?? 0) === $user->mailbox_id
            && $this->mailboxGrantsAccess($this->currentMailbox($user));
    }

    /**
     * Read from the database every time, never a cached relation: the admin may
     * have revoked access since the User was loaded (long-lived guards, workers).
     */
    private function currentMailbox(User $user): ?Mailbox
    {
        return Mailbox::query()->find($user->mailbox_id, ['id', 'is_active', 'webmail_access']);
    }
}
