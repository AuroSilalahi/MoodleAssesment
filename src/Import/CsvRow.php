<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** One data row exactly as it appears in the file, before any cleaning. */
final class CsvRow
{
    /** @param array<string, string> $values column name => raw value */
    public function __construct(
        public readonly int $line,
        public readonly array $values,
        public readonly ?string $problem = null,
    ) {
    }
}
