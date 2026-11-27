<?php

namespace Tests\Feature\Webmail\Fakes;

use App\Webmail\Contracts\MailSender;
use App\Webmail\Exceptions\ConnectionFailed;
use Symfony\Component\Mime\Email;

class FakeSender implements MailSender
{
    /** @var list<Email> */
    public array $sent = [];

    public bool $fail = false;

    public function testConnection(): void {}

    public function send(Email $email): string
    {
        if ($this->fail) {
            throw ConnectionFailed::because('El envío falló: simulado');
        }

        $this->sent[] = $email;

        return $email->getHeaders()->get('Message-ID')->getBodyAsString();
    }
}
