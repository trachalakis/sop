<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use RuntimeException;

/**
 * A write the Hours app refuses on purpose: thrown inside {@see HoursSupport::write()} so the transaction rolls back,
 * caught by the action, which answers it as the house JSON error. It carries the answer's pieces, not a response.
 */
final class HoursRefusal extends RuntimeException
{
    /** @param array<string, string> $fields */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}
