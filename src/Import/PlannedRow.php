<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class PlannedRow
{
    /**
     * @param ValidRow|null $row the cleaned row to write, set only for create and update
     * @param array<string, array{from: ?string, to: ?string}> $changes what an update changes
     */
    public function __construct(
        public readonly RowOutcome $outcome,
        public readonly ?ValidRow $row = null,
        public readonly array $changes = [],
    ) {
    }
}
