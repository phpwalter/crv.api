<?php

declare(strict_types=1);

namespace Crv\Api\Http;

use RuntimeException;
use Throwable;

/** An error the caller should see: HTTP status, message, optional headers. */
final class ApiError extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function notFound(string $what): self
    {
        return new self(404, "{$what} not found");
    }

    public static function badRequest(string $message): self
    {
        return new self(400, $message);
    }
}
