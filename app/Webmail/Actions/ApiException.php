<?php

namespace App\Webmail\Actions;

use App\Webmail\Exceptions\ConnectionFailed;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An error that maps to a JSON response with a human-readable message. */
class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function rejected(string $message): self
    {
        return new self($message, 422);
    }

    /** The remote server failed: nothing was changed locally. */
    public static function remote(ConnectionFailed $e): self
    {
        return new self($e->getMessage(), 502, $e);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }
}
