<?php

namespace App\Webmail\Senders;

use App\Webmail\Contracts\MailSender;
use App\Webmail\Exceptions\ConnectionFailed;
use Closure;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Sends through any Symfony Mailer transport: SMTP or a provider API bridge
 * (Mailjet, SES, Postmark...). Provider differences live in the drivers.
 */
class TransportSender implements MailSender
{
    /**
     * @param  null|Closure(): void  $probe  credential check for API transports,
     *                                       which have no connection to open
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly ?Closure $probe = null,
    ) {}

    public function testConnection(): void
    {
        try {
            if ($this->transport instanceof SmtpTransport) {
                $this->transport->start();
                $this->transport->stop();

                return;
            }

            if ($this->probe) {
                ($this->probe)();
            }
        } catch (TransportExceptionInterface $e) {
            throw ConnectionFailed::because('No se pudo conectar con el servidor de salida: '.$e->getMessage(), $e);
        }
    }

    public function send(Email $email): string
    {
        try {
            $sent = $this->transport->send($email);
        } catch (TransportExceptionInterface $e) {
            throw ConnectionFailed::because('El envío falló: '.$e->getMessage(), $e);
        }

        if ($sent === null) {
            throw ConnectionFailed::because('El transporte descartó el mensaje.');
        }

        return $sent->getMessageId();
    }
}
