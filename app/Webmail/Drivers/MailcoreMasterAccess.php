<?php

namespace App\Webmail\Drivers;

use App\Models\Mailbox;
use App\Webmail\Exceptions\ConnectionFailed;

/**
 * Resolves a local MailCore mailbox and the Dovecot master-user credentials
 * that open it. The master password lives only in server config, never in
 * the account row, so rotating it needs no data migration.
 */
class MailcoreMasterAccess
{
    public function configured(): bool
    {
        return filled(config('webmail.mailcore.master_user')) && filled(config('webmail.mailcore.master_password'));
    }

    public function mailbox(array $config): Mailbox
    {
        if (! $this->configured()) {
            throw ConnectionFailed::because('El acceso de administrador a buzones de MailCore no está configurado (WEBMAIL_MASTER_USER / WEBMAIL_MASTER_PASSWORD).');
        }

        $mailbox = Mailbox::query()->find((int) ($config['mailbox_id'] ?? 0));

        if ($mailbox === null) {
            throw ConnectionFailed::because('El buzón ya no existe en MailCore.');
        }

        if (! $mailbox->is_active) {
            throw ConnectionFailed::because("El buzón {$mailbox->email} está desactivado.");
        }

        return $mailbox;
    }

    public function username(Mailbox $mailbox): string
    {
        return $mailbox->email.config('webmail.mailcore.master_separator', '*').config('webmail.mailcore.master_user');
    }

    public function password(): string
    {
        return (string) config('webmail.mailcore.master_password');
    }
}
