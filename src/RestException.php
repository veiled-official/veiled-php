<?php

declare(strict_types=1);

namespace Veiled;

use RuntimeException;
use Throwable;

final class RestException extends RuntimeException
{

    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?array $responseBody = null,
        public readonly array $responseHeaders = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
