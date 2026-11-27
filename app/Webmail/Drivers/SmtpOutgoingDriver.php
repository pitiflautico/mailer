<?php

namespace App\Webmail\Drivers;

use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\OutgoingDriver;
use App\Webmail\Security\HostGuard;
use App\Webmail\Senders\TransportSender;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class SmtpOutgoingDriver implements OutgoingDriver
{
    public function __construct(private readonly HostGuard $guard) {}

    public function rules(): array
    {
        $encryption = $this->guard->allowsPrivateHosts() ? ['ssl', 'starttls', 'none'] : ['ssl', 'starttls'];

        return [
            'host' => ['required', 'string', 'max:253'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in($encryption)],
            'username' => ['nullable', 'string', 'max:320'],
            'password' => ['nullable', 'string', 'max:1024'],
            'validate_cert' => $this->guard->allowsPrivateHosts() ? ['boolean'] : ['accepted'],
        ];
    }

    public function endpoints(array $config): array
    {
        return [[(string) $config['host'], (int) $config['port']]];
    }

    public function sender(array $config): MailSender
    {
        return new TransportSender($this->transport($config));
    }

    public function transport(array $config): EsmtpTransport
    {
        // "smtps" = implicit TLS; "smtp" upgrades with STARTTLS when offered.
        $scheme = $config['encryption'] === 'ssl' ? 'smtps' : 'smtp';

        $options = ['verify_peer' => ($config['validate_cert'] ?? true) ? '1' : '0'];

        if ($config['encryption'] === 'none') {
            $options['auto_tls'] = 'false';
        } elseif ($config['encryption'] === 'starttls') {
            $options['require_tls'] = 'true';
        }

        $dsn = new Dsn(
            $scheme,
            $config['host'],
            $config['username'] ?? null ?: null,
            $config['password'] ?? null ?: null,
            (int) $config['port'],
            $options,
        );

        /** @var EsmtpTransport $transport */
        $transport = (new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory)->create($dsn);
        $transport->getStream()->setTimeout((int) config('webmail.connect_timeout', 15));

        return $transport;
    }
}
