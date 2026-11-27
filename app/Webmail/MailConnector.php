<?php

namespace App\Webmail;

use App\Models\MailAccount;
use App\Models\User;
use App\Webmail\Contracts\IncomingDriver;
use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Contracts\OutgoingDriver;
use App\Webmail\Contracts\RequiresAdmin;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Security\HostGuard;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * The single entry point from the webmail to remote mail servers.
 * Resolves drivers from config/webmail.php and enforces the SSRF guard
 * before any reader or sender is handed out.
 */
class MailConnector
{
    public function __construct(
        private readonly Container $container,
        private readonly HostGuard $guard,
    ) {}

    /** @return list<string> */
    public function incomingDriverNames(): array
    {
        return array_keys(config('webmail.incoming_drivers', []));
    }

    /** @return list<string> */
    public function outgoingDriverNames(): array
    {
        return array_keys(config('webmail.outgoing_drivers', []));
    }

    public function incomingDriver(string $name): IncomingDriver
    {
        $class = config("webmail.incoming_drivers.{$name}")
            ?? throw new InvalidArgumentException("Unknown incoming driver [{$name}]");

        return $this->container->make($class);
    }

    public function outgoingDriver(string $name): OutgoingDriver
    {
        $class = config("webmail.outgoing_drivers.{$name}")
            ?? throw new InvalidArgumentException("Unknown outgoing driver [{$name}]");

        return $this->container->make($class);
    }

    /**
     * Validates a driver config and returns only the validated keys.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validateIncoming(string $driver, array $config, string $prefix = 'incoming'): array
    {
        return $this->validate($this->incomingDriver($driver)->rules(), $config, $prefix);
    }

    /** @throws \Illuminate\Validation\ValidationException */
    public function validateOutgoing(string $driver, array $config, string $prefix = 'outgoing'): array
    {
        return $this->validate($this->outgoingDriver($driver)->rules(), $config, $prefix);
    }

    public function storeFor(string $driver, array $config): MailStore
    {
        $incoming = $this->incomingDriver($driver);
        $this->guardEndpoints($incoming->endpoints($config));

        return $incoming->store($config);
    }

    public function senderFor(string $driver, array $config): MailSender
    {
        $outgoing = $this->outgoingDriver($driver);
        $this->guardEndpoints($outgoing->endpoints($config));

        return $outgoing->sender($config);
    }

    public function store(MailAccount $account): MailStore
    {
        $this->assertAccountAllowed($account);

        return $this->storeFor($account->incoming_driver, $account->incoming_config);
    }

    public function sender(MailAccount $account): MailSender
    {
        $this->assertAccountAllowed($account);

        return $this->senderFor($account->outgoing_driver, $account->outgoing_config);
    }

    /** Whether $user may configure an account with these drivers. */
    public function driversAllowedFor(?User $user, string $incoming, string $outgoing): bool
    {
        $adminOnly = $this->incomingDriver($incoming) instanceof RequiresAdmin
            || $this->outgoingDriver($outgoing) instanceof RequiresAdmin;

        return ! $adminOnly || ($user?->isAdmin() ?? false);
    }

    /**
     * Admin-only drivers are re-checked on every connection, so revoking the
     * admin role immediately revokes access to master-user mailboxes.
     */
    private function assertAccountAllowed(MailAccount $account): void
    {
        if (! $this->driversAllowedFor($account->user, $account->incoming_driver, $account->outgoing_driver)) {
            throw ConnectionFailed::because('Esta cuenta requiere permisos de administrador.');
        }
    }

    /** @param list<array{0:string,1:int}> $endpoints */
    private function guardEndpoints(array $endpoints): void
    {
        foreach ($endpoints as [$host, $port]) {
            $this->guard->check($host, $port);
        }
    }

    private function validate(array $rules, array $config, string $prefix): array
    {
        $prefixed = [];
        foreach ($rules as $key => $rule) {
            $prefixed["{$prefix}.{$key}"] = $rule;
        }

        $validated = Validator::make([$prefix => $config], $prefixed)->validate();

        return $validated[$prefix] ?? [];
    }
}
