<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A row that failed validation. The reason is one of the brief's codes (for machines);
 * the message says exactly what is wrong (for people, and for rejects.csv).
 */
final class Rejection
{
    public function __construct(
        public readonly int $line,
        public readonly Reason $reason,
        public readonly string $message,
    ) {
    }
}
