<?php

namespace App\Webmail;

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\User;
use App\Webmail\Exceptions\ConnectionFailed;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * One-click "open this MailCore mailbox in my webmail" for admins: creates
 * (or reuses) a master-user account for the mailbox and checks it connects.
 */
class MailcoreAccountLinker
{
    public function __construct(private readonly MailConnector $connector) {}

    /**
     * @throws AuthorizationException when the user is not an admin
     * @throws ConnectionFailed when Dovecot rejects the master login
     */
    public function link(User $admin, Mailbox $mailbox): MailAccount
    {
        if (! $this->connector->driversAllowedFor($admin, 'mailcore', 'mailcore')) {
            throw new AuthorizationException('Solo los administradores pueden abrir buzones de MailCore.');
        }

        $account = $admin->mailAccounts()->firstOrNew(['email' => $mailbox->email]);

        $account->fill([
            'name' => $account->exists ? $account->name : $mailbox->email,
            'incoming_driver' => 'mailcore',
            'incoming_config' => ['mailbox_id' => $mailbox->id],
            'outgoing_driver' => 'mailcore',
            'outgoing_config' => ['mailbox_id' => $mailbox->id],
        ]);
        $account->setRelation('user', $admin);

        $this->connector->store($account)->testConnection();

        $account->last_error = null;
        $account->save();

        return $account;
    }
}
