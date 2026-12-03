<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class MobileMoneyLookupException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 502,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
