<?php

namespace App\Webmail\Contracts;

interface OutgoingDriver
{
    /** Laravel validation rules for this driver's config. */
    public function rules(): array;

    /** Hosts/ports that must pass the SSRF guard before connecting. @return list<array{0:string,1:int}> */
    public function endpoints(array $config): array;

    public function sender(array $config): MailSender;
}
