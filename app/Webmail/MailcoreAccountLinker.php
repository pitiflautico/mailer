<?php

namespace App\Webmail;

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\User;
use App\Webmail\Exceptions\ConnectionFailed;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Creates (or reuses) the master-user account that opens a Nebulio mailbox
 * in a user's webmail: any mailbox for admins, their own for mailbox users.
 */
class MailcoreAccountLinker
{
    public function __construct(
        private readonly MailConnector $connector,
        private readonly WebmailAccess $access,
    ) {}

    /**
     * @param  bool  $verify  log in to Dovecot before saving (admin flow); skipped at sign-in
     *
     * @throws AuthorizationException when the user may not open this mailbox
     * @throws ConnectionFailed when Dovecot rejects the master login
     */
    public function link(User $user, Mailbox $mailbox, bool $verify = true): MailAccount
    {
        $config = ['mailbox_id' => $mailbox->id];

        if (! $this->access->canConfigure($user, WebmailAccess::MAILCORE, $config, WebmailAccess::MAILCORE, $config)) {
            throw new AuthorizationException('No tienes acceso a este buzón.');
        }

        $account = $user->mailAccounts()->firstOrNew(['email' => $mailbox->email]);

        $account->fill([
            'name' => $account->exists ? $account->name : $mailbox->email,
            'incoming_driver' => WebmailAccess::MAILCORE,
            'incoming_config' => $config,
            'outgoing_driver' => WebmailAccess::MAILCORE,
            'outgoing_config' => $config,
        ]);
        $account->setRelation('user', $user);

        if ($verify) {
            $this->connector->store($account)->testConnection();
            $account->last_error = null;
        }

        $account->save();

        return $account;
    }
}
