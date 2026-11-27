<?php

namespace App\Webmail\Drivers;

use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\OutgoingDriver;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Senders\TransportSender;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Bridge\Mailjet\Transport\MailjetTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Sends through Mailjet's HTTP API. Mailjet is send-only: pair it with an
 * IMAP incoming driver to read mail.
 */
class MailjetOutgoingDriver implements OutgoingDriver
{
    public function rules(): array
    {
        return [
            'api_key' => ['required', 'string', 'max:255'],
            'api_secret' => ['required', 'string', 'max:255'],
        ];
    }

    public function endpoints(array $config): array
    {
        return []; // fixed vendor endpoint, nothing user-controlled
    }

    public function sender(array $config): MailSender
    {
        return new TransportSender($this->transport($config), fn () => $this->probe($config));
    }

    /** Validates the API credentials with a read-only call (sends nothing). */
    private function probe(array $config): void
    {
        $response = Http::withBasicAuth($config['api_key'], $config['api_secret'])
            ->timeout((int) config('webmail.connect_timeout', 15))
            ->get('https://api.mailjet.com/v3/REST/user');

        if ($response->status() === 401) {
            throw ConnectionFailed::because('Mailjet rechazó la API key o el secret.');
        }

        if (! $response->successful()) {
            throw ConnectionFailed::because("Mailjet respondió con el estado {$response->status()}.");
        }
    }

    public function transport(array $config): TransportInterface
    {
        $dsn = new Dsn('mailjet+api', 'default', $config['api_key'], $config['api_secret']);

        return (new MailjetTransportFactory)->create($dsn);
    }
}
