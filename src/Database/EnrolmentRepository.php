<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Import\StoredEnrolment;
use PDO;

final class EnrolmentRepository
{
    private ?bool $tableExists = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tableExists(): bool
    {
        if ($this->tableExists === null) {
            $found = $this->pdo->query("SELECT CASE WHEN to_regclass('enrolments') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
            $this->tableExists = (int) $found === 1;
        }

        return $this->tableExists;
    }

    /**
     * @param list<array{string, string}> $pairs [email, course_code] pairs, already cleaned
     * @return list<StoredEnrolment>
     */
    public function findByPairs(array $pairs): array
    {
        if ($pairs === [] || !$this->tableExists()) {
            return [];
        }

        $params = [];
        foreach ($pairs as [$email, $course]) {
            $params[] = $email;
            $params[] = $course;
        }
        $placeholders = implode(', ', array_fill(0, count($pairs), '(?, ?)'));

        $statement = $this->pdo->prepare(<<<SQL
            SELECT email, course_code, first_name, last_name, role, status,
                   EXTRACT(EPOCH FROM starts_at)::bigint AS starts_at,
                   EXTRACT(EPOCH FROM ends_at)::bigint AS ends_at,
                   EXTRACT(EPOCH FROM source_updated_at)::bigint AS source_updated_at,
                   notes, extra::text AS extra
            FROM enrolments
            WHERE (email, course_code) IN ($placeholders)
            SQL);
        $statement->execute($params);

        $stored = [];
        foreach ($statement->fetchAll() as $row) {
            $stored[] = new StoredEnrolment(
                $row['email'],
                $row['course_code'],
                $row['first_name'],
                $row['last_name'],
                $row['role'],
                $row['status'],
                (int) $row['starts_at'],
                (int) $row['ends_at'],
                (int) $row['source_updated_at'],
                $row['notes'],
                $row['extra'] === null ? null : json_decode($row['extra'], true, 512, JSON_THROW_ON_ERROR),
            );
        }

        return $stored;
    }
}
