<?php

namespace App\Webmail\Drivers;

use App\Webmail\Contracts\IncomingDriver;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Contracts\RequiresAdmin;
use App\Webmail\Stores\ImapStore;

/** Opens any mailbox of this server through the Dovecot master user (admins only). */
class MailcoreIncomingDriver implements IncomingDriver, RequiresAdmin
{
    public function __construct(private readonly MailcoreMasterAccess $access) {}

    public function rules(): array
    {
        return [
            'mailbox_id' => ['required', 'integer', 'exists:mailboxes,id'],
        ];
    }

    public function endpoints(array $config): array
    {
        return []; // server-configured host, nothing user-controlled
    }

    public function store(array $config): MailStore
    {
        $mailbox = $this->access->mailbox($config);
        $imap = config('webmail.mailcore.imap');

        return new ImapStore([
            'host' => $imap['host'],
            'port' => (int) $imap['port'],
            'username' => $this->access->username($mailbox),
            'password' => $this->access->password(),
            'encryption' => $imap['encryption'] === 'none' ? '' : $imap['encryption'],
            'validate_cert' => (bool) $imap['validate_cert'],
            'timeout' => (int) config('webmail.connect_timeout', 15),
        ]);
    }
}
