<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Import\GroupIndex;
use EnrolmentSync\Import\ValidRow;
use PDO;

final class EnrolmentWriter
{
    private const MAX_ROWS = 5000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Inserts new rows and updates existing ones, except where the stored row is newer than the file row.
     *
     * @param list<ValidRow> $rows at most one row per email and course
     * @return list<string> GroupIndex keys of the rows that were actually written
     */
    public function upsert(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('At most ' . self::MAX_ROWS . ' rows can be written at once');
        }

        $values = [];
        $params = [];
        foreach ($rows as $row) {
            $values[] = '(?, ?, ?, ?, ?, CAST(? AS timestamptz), CAST(? AS timestamptz), ?, CAST(? AS timestamptz), ?, CAST(? AS jsonb))';
            array_push(
                $params,
                $row->email,
                $row->firstName,
                $row->lastName,
                $row->courseCode,
                $row->role,
                self::time($row->startsAt),
                self::time($row->endsAt),
                $row->status,
                self::time($row->sourceUpdatedAt),
                $row->notes,
                $row->extra === null ? null : json_encode($row->extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO enrolments (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at, notes, extra) VALUES '
            . implode(', ', $values)
            . <<<'SQL'
             ON CONFLICT (email, course_code) DO UPDATE SET
                first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                notes = EXCLUDED.notes,
                extra = EXCLUDED.extra,
                updated_at = now()
            WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
            RETURNING email, course_code
            SQL,
        );
        $statement->execute($params);

        $written = [];
        foreach ($statement->fetchAll() as $row) {
            $written[] = GroupIndex::key($row['email'], $row['course_code']);
        }

        return $written;
    }

    private static function time(\DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:sP');
    }
}
