<?php

namespace App\Webmail\Data;

final readonly class Address
{
    public function __construct(
        public string $email,
        public string $name = '',
    ) {}

    public function toArray(): array
    {
        return ['email' => $this->email, 'name' => $this->name];
    }
}
