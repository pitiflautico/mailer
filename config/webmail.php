<?php

use App\Webmail\Drivers\ImapIncomingDriver;
use App\Webmail\Drivers\MailcoreIncomingDriver;
use App\Webmail\Drivers\MailcoreOutgoingDriver;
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
        'mailcore' => MailcoreIncomingDriver::class,
    ],

    'outgoing_drivers' => [
        'smtp' => SmtpOutgoingDriver::class,
        'mailjet' => MailjetOutgoingDriver::class,
        'mailcore' => MailcoreOutgoingDriver::class,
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

    // Host IMAP/SMTP of this server, used by the "MailCore" account preset.
    // Falls back to the host of APP_URL when empty.
    'mailcore_host' => env('WEBMAIL_MAILCORE_HOST'),

    /*
    |--------------------------------------------------------------------------
    | Cache synchronisation
    |--------------------------------------------------------------------------
    |
    | initial_messages: a folder's first sync only pulls roughly the newest N
    |   messages (derived from UIDNEXT); older mail is not downloaded.
    | batch_size: headers fetched per round trip.
    | flag_window: how many of the newest cached messages per folder get their
    |   flags re-checked (and expunge detection) on every pass.
    | snippets_per_pass / snippet_max_size: previews are built from the body, so
    |   each pass fetches at most N bodies of messages up to this many bytes;
    |   everything else is filled lazily when the message is opened.
    |
    */

    'sync' => [
        'initial_messages' => (int) env('WEBMAIL_SYNC_INITIAL', 500),
        'batch_size' => (int) env('WEBMAIL_SYNC_BATCH', 200),
        'flag_window' => (int) env('WEBMAIL_SYNC_FLAG_WINDOW', 300),
        'snippets_per_pass' => (int) env('WEBMAIL_SYNC_SNIPPETS', 20),
        'snippet_max_size' => (int) env('WEBMAIL_SYNC_SNIPPET_MAX_SIZE', 262144),
    ],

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

    /*
    |--------------------------------------------------------------------------
    | Admin access to this server's mailboxes (Dovecot master user)
    |--------------------------------------------------------------------------
    |
    | Admins open any MailCore mailbox as "<mailbox><separator><master_user>"
    | with the master password. The password stays here (env), never in DB.
    | See docs/webmail/MASTER_USER.md for the Dovecot side.
    |
    */

    'mailcore' => [
        'master_user' => env('WEBMAIL_MASTER_USER'),
        'master_password' => env('WEBMAIL_MASTER_PASSWORD'),
        'master_separator' => env('WEBMAIL_MASTER_SEPARATOR', '*'),
        'imap' => [
            'host' => env('WEBMAIL_MAILCORE_IMAP_HOST', '127.0.0.1'),
            'port' => (int) env('WEBMAIL_MAILCORE_IMAP_PORT', 993),
            'encryption' => env('WEBMAIL_MAILCORE_IMAP_ENCRYPTION', 'ssl'),
            'validate_cert' => (bool) env('WEBMAIL_MAILCORE_IMAP_VALIDATE_CERT', true),
        ],
        'smtp' => [
            'host' => env('WEBMAIL_MAILCORE_SMTP_HOST', '127.0.0.1'),
            'port' => (int) env('WEBMAIL_MAILCORE_SMTP_PORT', 587),
            'encryption' => env('WEBMAIL_MAILCORE_SMTP_ENCRYPTION', 'starttls'),
            'validate_cert' => (bool) env('WEBMAIL_MAILCORE_SMTP_VALIDATE_CERT', true),
            'auth' => (bool) env('WEBMAIL_MAILCORE_SMTP_AUTH', true),
        ],
    ],

];
