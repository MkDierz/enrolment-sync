<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http;

use RuntimeException;

/**
 * An HTTP-layer error with its status and machine-readable code.
 * ErrorMiddleware renders it as {"error":{"code":...,"message":...}}.
 */
final class ApiException extends RuntimeException
{
    public function __construct(
        private readonly int $statusCode,
        private readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
