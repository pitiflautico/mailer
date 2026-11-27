<?php

use App\Webmail\Drivers\ImapIncomingDriver;
use App\Webmail\Drivers\MailjetOutgoingDriver;
use App\Webmail\Drivers\SmtpOutgoingDriver;

return [

    /*
    |--------------------------------------------------------------------------
    | Connection drivers
    |--------------------------------------------------------------------------
    |
    | An account is an incoming driver (how mail is read) plus an outgoing
    | driver (how mail is sent). Adding a provider means adding a class here;
    | nothing else in the webmail knows about concrete providers.
    |
    */

    'incoming_drivers' => [
        'imap' => ImapIncomingDriver::class,
    ],

    'outgoing_drivers' => [
        'smtp' => SmtpOutgoingDriver::class,
        'mailjet' => MailjetOutgoingDriver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound connection guard (SSRF)
    |--------------------------------------------------------------------------
    |
    | Users type the host of their mail servers, which makes this server open
    | sockets on their behalf. Only mail ports are allowed and, unless
    | explicitly enabled (local development), private/loopback addresses are
    | refused so nobody can reach internal services such as Redis or MySQL.
    |
    */

    'allowed_ports' => [25, 143, 465, 587, 993, 2525],

    'allow_private_hosts' => (bool) env('WEBMAIL_ALLOW_PRIVATE_HOSTS', false),

    // Extra ports allowed only together with private hosts (dev Dovecot/Mailpit).
    'dev_ports' => array_filter(array_map('intval', explode(',', (string) env('WEBMAIL_DEV_PORTS', '')))),

    'connect_timeout' => (int) env('WEBMAIL_CONNECT_TIMEOUT', 15),

    /*
    |--------------------------------------------------------------------------
    | Compose / send limits
    |--------------------------------------------------------------------------
    */

    'compose' => [
        // Total size of all attachments of one message, in MB.
        'max_attachments_mb' => (int) env('WEBMAIL_MAX_ATTACHMENTS_MB', 25),
        // to + cc + bcc per message.
        'max_recipients' => (int) env('WEBMAIL_MAX_RECIPIENTS', 100),
        // Sends per minute per user.
        'send_per_minute' => (int) env('WEBMAIL_SEND_PER_MINUTE', 30),
    ],

];
