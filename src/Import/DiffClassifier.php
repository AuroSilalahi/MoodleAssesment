<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRepository;

final class DiffClassifier
{
    private const MAX_BATCH = 5000;

    private readonly int $batchSize;

    public function __construct(private readonly EnrolmentRepository $repository, int $batchSize = 500)
    {
        $this->batchSize = max(1, min($batchSize, self::MAX_BATCH));
    }

    /**
     * @param iterable<ValidRow|RowOutcome> $results
     * @return \Generator<int, PlannedRow>
     */
    public function classify(iterable $results): \Generator
    {
        $batch = [];
        foreach ($results as $result) {
            $batch[] = $result;
            if (count($batch) >= $this->batchSize) {
                foreach ($this->resolve($batch) as $planned) {
                    yield $planned;
                }
                $batch = [];
            }
        }

        foreach ($this->resolve($batch) as $planned) {
            yield $planned;
        }
    }

    /**
     * @param list<ValidRow|RowOutcome> $batch
     * @return list<PlannedRow>
     */
    private function resolve(array $batch): array
    {
        $pairs = [];
        foreach ($batch as $item) {
            if ($item instanceof ValidRow) {
                $pairs[] = [$item->email, $item->courseCode];
            }
        }

        $stored = [];
        foreach ($this->repository->findByPairs($pairs) as $enrolment) {
            $stored[GroupIndex::key($enrolment->email, $enrolment->courseCode)] = $enrolment;
        }

        $planned = [];
        foreach ($batch as $item) {
            $planned[] = $item instanceof ValidRow
                ? $this->plan($item, $stored[GroupIndex::keyFor($item)] ?? null)
                : new PlannedRow($item);
        }

        return $planned;
    }

    private function plan(ValidRow $row, ?StoredEnrolment $stored): PlannedRow
    {
        if ($stored === null) {
            return new PlannedRow(new RowOutcome($row->line, Action::Create, Reason::Ok), $row);
        }

        $fileUpdated = $row->sourceUpdatedAt->getTimestamp();
        if ($fileUpdated < $stored->sourceUpdatedAt) {
            return new PlannedRow(new RowOutcome($row->line, Action::Skip, Reason::StaleSource, sprintf(
                'The file row (source_updated_at %s) is older than the stored row (%s); stored values kept',
                self::time($fileUpdated),
                self::time($stored->sourceUpdatedAt),
            )));
        }

        $changes = $this->changes($row, $stored);
        if ($changes === []) {
            return new PlannedRow(new RowOutcome($row->line, Action::Unchanged, Reason::Ok));
        }

        return new PlannedRow(
            new RowOutcome($row->line, Action::Update, Reason::Ok, self::describe($changes)),
            $row,
            $changes,
        );
    }

    /** @return array<string, array{from: ?string, to: ?string}> */
    private function changes(ValidRow $row, StoredEnrolment $stored): array
    {
        $compared = [
            'first_name' => [$stored->firstName, $row->firstName],
            'last_name' => [$stored->lastName, $row->lastName],
            'role' => [$stored->role, $row->role],
            'status' => [$stored->status, $row->status],
            'starts_at' => [$stored->startsAt, $row->startsAt->getTimestamp()],
            'ends_at' => [$stored->endsAt, $row->endsAt->getTimestamp()],
            'source_updated_at' => [$stored->sourceUpdatedAt, $row->sourceUpdatedAt->getTimestamp()],
            'notes' => [$stored->notes, $row->notes],
            'extra' => [self::canonical($stored->extra), self::canonical($row->extra)],
        ];

        $changes = [];
        foreach ($compared as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[$field] = ['from' => self::show($field, $from), 'to' => self::show($field, $to)];
            }
        }

        return $changes;
    }

    /**
     * @param array<string, string>|null $extra
     * @return array<string, string>|null
     */
    private static function canonical(?array $extra): ?array
    {
        if ($extra === null || $extra === []) {
            return null;
        }
        ksort($extra);

        return $extra;
    }

    private static function show(string $field, mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            str_ends_with($field, '_at') => self::time($value),
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }

    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    /** @param array<string, array{from: ?string, to: ?string}> $changes */
    private static function describe(array $changes): string
    {
        $parts = [];
        foreach ($changes as $field => $change) {
            $parts[] = sprintf('%s: %s -> %s', $field, $change['from'] ?? '(empty)', $change['to'] ?? '(empty)');
        }

        return implode('; ', $parts);
    }
}
