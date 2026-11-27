<?php

namespace App\Webmail\Drivers;

use App\Webmail\Contracts\IncomingDriver;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Security\HostGuard;
use App\Webmail\Stores\ImapStore;
use Illuminate\Validation\Rule;

class ImapIncomingDriver implements IncomingDriver
{
    public function __construct(private readonly HostGuard $guard) {}

    public function rules(): array
    {
        // Cleartext and unverified certificates only make sense against a local dev server.
        $encryption = $this->guard->allowsPrivateHosts() ? ['ssl', 'starttls', 'none'] : ['ssl', 'starttls'];

        return [
            'host' => ['required', 'string', 'max:253'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in($encryption)],
            'username' => ['required', 'string', 'max:320'],
            'password' => ['required', 'string', 'max:1024'],
            'validate_cert' => $this->guard->allowsPrivateHosts() ? ['boolean'] : ['accepted'],
        ];
    }

    public function endpoints(array $config): array
    {
        return [[(string) $config['host'], (int) $config['port']]];
    }

    public function store(array $config): MailStore
    {
        return new ImapStore([
            'host' => $config['host'],
            'port' => (int) $config['port'],
            'username' => $config['username'],
            'password' => $config['password'],
            'encryption' => $config['encryption'] === 'none' ? '' : $config['encryption'],
            'validate_cert' => (bool) ($config['validate_cert'] ?? true),
            'timeout' => (int) config('webmail.connect_timeout', 15),
        ]);
    }
}
