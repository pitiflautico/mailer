<?php

namespace App\Webmail\Security;

use App\Webmail\Exceptions\HostNotAllowed;

/**
 * Refuses outbound mail connections to non-mail ports and, unless private
 * hosts are enabled (local development), to private/loopback/reserved IPs.
 *
 * Known limitation: the host is resolved here and again by the socket layer,
 * so a hostile DNS server could rebind between both lookups. The port
 * allow-list keeps the blast radius to mail protocols even then.
 */
class HostGuard
{
    /** @var callable(string): list<string> */
    private $resolver;

    /**
     * @param  list<int>  $allowedPorts
     * @param  list<int>  $devPorts
     * @param  null|callable(string): list<string>  $resolver
     */
    public function __construct(
        private readonly array $allowedPorts,
        private readonly bool $allowPrivateHosts,
        private readonly array $devPorts = [],
        ?callable $resolver = null,
    ) {
        $this->resolver = $resolver ?? self::dnsResolver(...);
    }

    public static function fromConfig(): self
    {
        return new self(
            array_map('intval', config('webmail.allowed_ports', [])),
            (bool) config('webmail.allow_private_hosts', false),
            array_map('intval', config('webmail.dev_ports', [])),
        );
    }

    public function allowsPrivateHosts(): bool
    {
        return $this->allowPrivateHosts;
    }

    public function check(string $host, int $port): void
    {
        $host = trim($host);

        if ($host === '' || preg_match('/[\s\/@:]/', $host) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            throw HostNotAllowed::because("Servidor no válido: {$host}");
        }

        $ports = $this->allowPrivateHosts ? [...$this->allowedPorts, ...$this->devPorts] : $this->allowedPorts;

        if (! in_array($port, $ports, true)) {
            throw HostNotAllowed::because("Puerto {$port} no permitido. Usa uno de: ".implode(', ', $this->allowedPorts));
        }

        if ($this->allowPrivateHosts) {
            return;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);

        if ($ips === []) {
            throw HostNotAllowed::because("No se pudo resolver el servidor {$host}");
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw HostNotAllowed::because("El servidor {$host} apunta a una dirección interna no permitida");
            }
        }
    }

    /** @return list<string> */
    private static function dnsResolver(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
