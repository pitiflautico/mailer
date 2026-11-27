<?php

namespace App\Webmail\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A remote mail server could not be reached or rejected our credentials.
 * The message is safe to show to the account owner (no secrets inside).
 */
class ConnectionFailed extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new static($reason, 0, $previous);
    }
}
