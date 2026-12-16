<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Database\EnrolmentWriter;
use EnrolmentSync\Import\GroupIndex;
use EnrolmentSync\Import\ValidRow;
use EnrolmentSync\Tests\DatabaseTestCase;

final class EnrolmentWriterTest extends DatabaseTestCase
{
    /** @param array<string, mixed> $changes */
    private static function row(array $changes = []): ValidRow
    {
        $v = [
            'email' => 'a@example.com', 'first' => 'Ann', 'last' => 'Lee', 'course' => 'CS101', 'role' => 'student',
            'status' => 'active', 'starts' => '2026-03-10 20:00:00', 'ends' => '2026-11-11 04:00:00',
            'updated' => '2026-02-09 19:00:00', 'notes' => null, 'extra' => null, ...$changes,
        ];
        $utc = new \DateTimeZone('UTC');

        return new ValidRow(
            1, $v['email'], $v['first'], $v['last'], $v['course'], $v['role'], $v['status'],
            new \DateTimeImmutable($v['starts'], $utc), new \DateTimeImmutable($v['ends'], $utc),
            new \DateTimeImmutable($v['updated'], $utc), $v['notes'], $v['extra'],
        );
    }

    /** @return array<string, mixed> */
    private function fetch(string $email = 'a@example.com'): array
    {
        $statement = $this->pdo->prepare(
            "SELECT last_name, role, notes, extra::text AS extra, sync_rev, created_at, updated_at,
                    to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS starts_at,
                    to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS source_updated_at
             FROM enrolments WHERE email = :email",
        );
        $statement->execute(['email' => $email]);

        return $statement->fetch();
    }

    public function testNewRowsAreInsertedWithUtcTimesNotesAndExtra(): void
    {
        $this->createTable();

        $written = (new EnrolmentWriter($this->pdo))->upsert([
            self::row(['notes' => 'Hello', 'extra' => ['campus' => 'B']]),
        ]);

        self::assertSame([GroupIndex::key('a@example.com', 'CS101')], $written);
        $row = $this->fetch();
        self::assertSame('2026-03-10 20:00:00', $row['starts_at']);
        self::assertSame('Hello', $row['notes']);
        self::assertSame('{"campus": "B"}', $row['extra']);
        self::assertSame('80bf0e70', $row['sync_rev']);
    }

    public function testNothingIsWrittenForAnEmptyList(): void
    {
        $this->createTable();

        self::assertSame([], (new EnrolmentWriter($this->pdo))->upsert([]));
    }

    public function testANewerRowReplacesTheStoredOneAndKeepsCreatedAt(): void
    {
        $this->createTable();
        $writer = new EnrolmentWriter($this->pdo);
        $writer->upsert([self::row()]);
        $this->pdo->exec("UPDATE enrolments SET created_at = '2000-01-02', updated_at = '2000-01-03'");

        $written = $writer->upsert([self::row(['last' => 'Smith', 'role' => 'teacher', 'updated' => '2026-02-10 19:00:00'])]);

        self::assertCount(1, $written);
        $row = $this->fetch();
        self::assertSame('Smith', $row['last_name']);
        self::assertSame('teacher', $row['role']);
        self::assertSame('2026-02-10 19:00:00', $row['source_updated_at']);
        self::assertSame('2000-01-02 00:00:00+00', $row['created_at']);
        self::assertTrue($row['updated_at'] > '2001-01-01');
    }

    public function testAnOlderRowDoesNotOverwriteTheStoredOne(): void
    {
        $this->createTable();
        $writer = new EnrolmentWriter($this->pdo);
        $writer->upsert([self::row(['last' => 'Newest', 'updated' => '2026-02-20 19:00:00'])]);

        $written = $writer->upsert([self::row(['last' => 'Older', 'updated' => '2026-02-10 19:00:00'])]);

        self::assertSame([], $written);
        self::assertSame('Newest', $this->fetch()['last_name']);
    }

    public function testAnEqualTimeLetsTheFileRowWin(): void
    {
        $this->createTable();
        $writer = new EnrolmentWriter($this->pdo);
        $writer->upsert([self::row(['last' => 'Before'])]);

        $written = $writer->upsert([self::row(['last' => 'After'])]);

        self::assertCount(1, $written);
        self::assertSame('After', $this->fetch()['last_name']);
    }

    public function testOnlyTheRowsActuallyWrittenAreReported(): void
    {
        $this->createTable();
        $writer = new EnrolmentWriter($this->pdo);
        $writer->upsert([self::row(['email' => 'old@example.com', 'updated' => '2026-02-20 19:00:00'])]);

        $written = $writer->upsert([
            self::row(['email' => 'new@example.com']),
            self::row(['email' => 'old@example.com', 'updated' => '2026-02-10 19:00:00']),
        ]);

        self::assertSame([GroupIndex::key('new@example.com', 'CS101')], $written);
        self::assertSame(2, $this->countRows());
    }

    public function testMoreThanTheMaximumIsRefused(): void
    {
        $this->createTable();
        $this->expectException(\InvalidArgumentException::class);

        (new EnrolmentWriter($this->pdo))->upsert(array_fill(0, 5001, self::row()));
    }
}
