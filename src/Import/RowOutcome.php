<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** The final verdict on one row: what happens to it, and why. */
final class RowOutcome
{
    public function __construct(
        public readonly int $line,
        public readonly Action $action,
        public readonly Reason $reason,
        public readonly string $message = '',
    ) {
    }
}
