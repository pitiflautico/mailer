<?php

namespace App\Webmail\Drivers;

use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\OutgoingDriver;
use App\Webmail\Contracts\RequiresAdmin;
use App\Webmail\Senders\TransportSender;

/**
 * Sends as a mailbox of this server. Authenticates against Postfix (Dovecot
 * SASL) with the master user, or relays without auth when smtp.auth=false
 * (app on the same host as Postfix, or Mailpit in development).
 */
class MailcoreOutgoingDriver implements OutgoingDriver, RequiresAdmin
{
    public function __construct(
        private readonly MailcoreMasterAccess $access,
        private readonly SmtpOutgoingDriver $smtp,
    ) {}

    public function rules(): array
    {
        return [
            'mailbox_id' => ['required', 'integer', 'exists:mailboxes,id'],
        ];
    }

    public function endpoints(array $config): array
    {
        return [];
    }

    public function sender(array $config): MailSender
    {
        $mailbox = $this->access->mailbox($config);
        $smtp = config('webmail.mailcore.smtp');
        $auth = (bool) $smtp['auth'];

        return new TransportSender($this->smtp->transport([
            'host' => $smtp['host'],
            'port' => (int) $smtp['port'],
            'encryption' => $smtp['encryption'],
            'username' => $auth ? $this->access->username($mailbox) : null,
            'password' => $auth ? $this->access->password() : null,
            'validate_cert' => (bool) $smtp['validate_cert'],
        ]));
    }
}
