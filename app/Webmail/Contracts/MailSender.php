<?php

namespace App\Webmail\Contracts;

use Symfony\Component\Mime\Email;

/**
 * Delivers a fully built message. Building the MIME is not the sender's job,
 * so the exact same message can be stored in the "Sent" folder afterwards.
 */
interface MailSender
{
    public function testConnection(): void;

    /** Returns the Message-ID the transport assigned/kept. */
    public function send(Email $email): string;
}
