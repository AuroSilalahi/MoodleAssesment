<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class RejectsExporter
{
    public function __construct(private readonly ImportPlanner $planner)
    {
    }

    public static function needsFixing(RowOutcome $outcome): bool
    {
        return in_array($outcome->action, [Action::Skip, Action::Conflict], true)
            && $outcome->reason !== Reason::StaleSource;
    }

    /**
     * Writes the rows that need fixing as CSV and returns how many there were.
     *
     * @param resource $out
     */
    public function write(string $path, $out): int
    {
        $rows = (new CsvReader($path))->rows();
        $headerWritten = false;
        $count = 0;

        foreach ($this->planner->plan($path) as $planned) {
            $csvRow = $rows->current();
            $rows->next();

            if ($csvRow === null || $csvRow->line !== $planned->outcome->line) {
                throw new \LogicException('The plan and the file are out of step at line ' . $planned->outcome->line);
            }
            if (!$headerWritten) {
                $this->put($out, ['line', ...array_keys($csvRow->values), 'reject_reason', 'reject_message']);
                $headerWritten = true;
            }
            if (!self::needsFixing($planned->outcome)) {
                continue;
            }

            $this->put($out, [
                $csvRow->line,
                ...array_values($csvRow->values),
                $planned->outcome->reason->value,
                $planned->outcome->message,
            ]);
            $count++;
        }

        if (!$headerWritten) {
            $this->put($out, ['line', ...CsvReader::REQUIRED_COLUMNS, 'reject_reason', 'reject_message']);
        }

        return $count;
    }

    /**
     * @param resource $out
     * @param list<int|string> $fields
     */
    private function put($out, array $fields): void
    {
        fputcsv($out, $fields, ',', '"', '');
    }
}
