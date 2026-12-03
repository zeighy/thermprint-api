<?php
declare(strict_types=1);

namespace Thermprint\Api;

/** An error that is safe to show to the API client. */
final class ApiException extends \RuntimeException
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
