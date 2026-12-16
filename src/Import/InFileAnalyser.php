<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Compares the rows of ONE file with each other (the database is not involved).
 *
 * It reads the file twice, so it never holds the rows in memory:
 *   pass 1: validate every row and count, per (email, course), which roles appear and how many rows;
 *   pass 2: read again and decide each row.
 *
 * Every row produces exactly one result, in file order:
 *   - a RowOutcome when the row is already decided (rejected, duplicate, stale, or role conflict);
 *   - a ValidRow when the row survives and still has to be compared with the database.
 *
 * Rules (rows that failed validation take no part):
 *   - same email and course with different roles: every such row is a conflict (role_conflict_in_file);
 *   - otherwise the first row wins; a later row with the same email, course and role is skipped as
 *     stale_source if its source_updated_at is older than the first row's, else as duplicate_in_file.
 */
final class InFileAnalyser
{
    public function __construct(private readonly RowValidator $validator = new RowValidator())
    {
    }

    /**
     * Throws CsvException straight away when the file cannot be read.
     *
     * @return \Generator<int, ValidRow|RowOutcome>
     */
    public function analyse(string $path): \Generator
    {
        $groups = $this->countGroups(new CsvReader($path));

        return $this->decide(new CsvReader($path), $groups);
    }

    private function countGroups(CsvReader $reader): GroupIndex
    {
        $groups = new GroupIndex();

        foreach ($reader->rows() as $csvRow) {
            $result = $this->validator->validate($csvRow);
            if ($result instanceof ValidRow) {
                $groups->add(GroupIndex::keyFor($result), $result->role);
            }
        }

        return $groups;
    }

    /** @return \Generator<int, ValidRow|RowOutcome> */
    private function decide(CsvReader $reader, GroupIndex $groups): \Generator
    {
        /** @var array<string, array{int, int}> $winners key => [line, source_updated_at] of the first row, only for pairs with several rows */
        $winners = [];

        foreach ($reader->rows() as $csvRow) {
            $result = $this->validator->validate($csvRow);

            if ($result instanceof Rejection) {
                yield new RowOutcome($result->line, Action::Skip, $result->reason, $result->message);
                continue;
            }

            $key = GroupIndex::keyFor($result);

            if ($groups->hasConflict($key)) {
                yield new RowOutcome($result->line, Action::Conflict, Reason::RoleConflictInFile, sprintf(
                    '%s has more than one role in course %s in this file (%s)',
                    $result->email,
                    $result->courseCode,
                    implode(', ', $groups->roles($key)),
                ));
            } elseif (!isset($winners[$key])) {
                if ($groups->remaining($key) > 1) {
                    $winners[$key] = [$result->line, $result->sourceUpdatedAt->getTimestamp()];
                }
                yield $result; // the first row of its pair: it survives
            } else {
                [$firstLine, $firstUpdated] = $winners[$key];
                $older = $result->sourceUpdatedAt->getTimestamp() < $firstUpdated;

                yield new RowOutcome(
                    $result->line,
                    Action::Skip,
                    $older ? Reason::StaleSource : Reason::DuplicateInFile,
                    $older
                        ? "Same email, course and role as line $firstLine, but older (source_updated_at)"
                        : "Same email, course and role as line $firstLine; the first occurrence wins",
                );
            }

            $groups->consume($key);
            if ($groups->remaining($key) === 0) {
                unset($winners[$key]);
            }
        }
    }
}
