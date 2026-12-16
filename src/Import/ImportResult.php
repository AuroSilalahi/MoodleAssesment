<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportResult
{
    public function __construct(
        public readonly int $rows,
        public readonly int $created,
        public readonly int $updated,
        public readonly int $unchanged,
        public readonly int $skipped,
        public readonly int $conflicts,
        public readonly int $changedMeanwhile,
        public readonly float $seconds,
    ) {
    }

    /** @return array<string, int|float> */
    public function toArray(): array
    {
        return [
            'rows' => $this->rows,
            'created' => $this->created,
            'updated' => $this->updated,
            'unchanged' => $this->unchanged,
            'skipped' => $this->skipped,
            'conflicts' => $this->conflicts,
            'changed_meanwhile' => $this->changedMeanwhile,
            'seconds' => round($this->seconds, 2),
        ];
    }
}
