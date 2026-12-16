<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    private const STORED_DEFAULTS = [
        'email' => 'a@example.com',
        'first_name' => 'Ann',
        'last_name' => 'Lee',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-11 09:00:00',
        'ends_at' => '2026-11-11 17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-10 08:00:00',
        'notes' => null,
        'extra' => null,
    ];

    protected PDO $pdo;
    private string $schema = '';

    protected function setUp(): void
    {
        $this->pdo = Connection::create(Config::fromEnv());
        $this->schema = 'test_' . bin2hex(random_bytes(6));
        $this->pdo->exec("CREATE SCHEMA {$this->schema}");
        $this->pdo->exec("SET search_path TO {$this->schema}");
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DROP SCHEMA {$this->schema} CASCADE");
    }

    protected function newConnection(): PDO
    {
        $pdo = Connection::create(Config::fromEnv());
        $pdo->exec("SET search_path TO {$this->schema}");

        return $pdo;
    }

    protected function createTable(): void
    {
        Schema::create($this->pdo);
    }

    /** Times are local (Pacific/Auckland), as in the CSV files. @param array<string, ?string> $changes */
    protected function store(array $changes = []): void
    {
        $this->pdo->prepare(<<<'SQL'
            INSERT INTO enrolments (email, first_name, last_name, course_code, role, starts_at, ends_at, status,
                                    source_updated_at, notes, extra)
            VALUES (:email, :first_name, :last_name, :course_code, :role,
                    CAST(:starts_at AS timestamp) AT TIME ZONE 'Pacific/Auckland',
                    CAST(:ends_at AS timestamp) AT TIME ZONE 'Pacific/Auckland',
                    :status,
                    CAST(:source_updated_at AS timestamp) AT TIME ZONE 'Pacific/Auckland',
                    :notes, CAST(:extra AS jsonb))
            SQL)->execute([...self::STORED_DEFAULTS, ...$changes]);
    }

    protected function countRows(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }
}
