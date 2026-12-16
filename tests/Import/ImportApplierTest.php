<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\ImportApplier;
use EnrolmentSync\Import\ImportBusyException;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Tests\DatabaseTestCase;
use EnrolmentSync\Tests\TempDirectory;

final class ImportApplierTest extends DatabaseTestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    /** @var list<string> */
    private array $tempFiles = [];
    private string $logDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDirectory = sys_get_temp_dir() . '/sync_apply_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        TempDirectory::remove($this->logDirectory);
        parent::tearDown();
    }

    private static function row(string $email, string $last = 'Lee', string $updated = '2026-02-10T08:00:00', string $role = 'student'): string
    {
        return "$email,Ann,$last,CS101,$role,2026-03-11T09:00:00,2026-11-11T17:00:00,active,$updated";
    }

    /** @param list<string> $rows */
    private function file(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, self::HEADER . "\n" . implode("\n", $rows) . "\n");
        $this->tempFiles[] = $path;

        return $path;
    }

    private function log(): ImportLog
    {
        return new ImportLog($this->logDirectory . '/imports.jsonl');
    }

    /** @return list<array<string, mixed>> */
    private function logEntries(): array
    {
        $path = $this->logDirectory . '/imports.jsonl';

        return is_file($path)
            ? array_map(static fn (string $l): array => json_decode($l, true), file($path, FILE_IGNORE_NEW_LINES))
            : [];
    }

    private function snapshot(): string
    {
        return (string) $this->pdo->query("SELECT coalesce(md5(string_agg(e::text, '|' ORDER BY id)), '') FROM enrolments e")->fetchColumn();
    }

    public function testCreatesUpdatesAndLeavesTheRestAlone(): void
    {
        $this->createTable();
        $this->store(['email' => 'same@example.com']);
        $this->store(['email' => 'older@example.com', 'last_name' => 'Old', 'source_updated_at' => '2026-02-05 08:00:00']);
        $this->store(['email' => 'newer@example.com', 'last_name' => 'Keep', 'source_updated_at' => '2026-02-20 08:00:00']);

        $result = (new ImportApplier($this->pdo))->apply($this->file([
            self::row('same@example.com'),
            self::row('older@example.com'),
            self::row('newer@example.com', 'Changed'),
            self::row('brand-new@example.com'),
            self::row('broken@@example.com'),
        ]));

        self::assertSame(5, $result->rows);
        self::assertSame(1, $result->created);
        self::assertSame(1, $result->updated);
        self::assertSame(1, $result->unchanged);
        self::assertSame(2, $result->skipped);
        self::assertSame(0, $result->conflicts);
        self::assertSame(0, $result->changedMeanwhile);
        self::assertSame(4, $this->countRows());

        $names = $this->pdo->query('SELECT email, last_name FROM enrolments ORDER BY email')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame('Lee', $names['brand-new@example.com']);
        self::assertSame('Lee', $names['older@example.com']);
        self::assertSame('Keep', $names['newer@example.com']);
    }

    public function testTheSampleFileGivesTheExpectedNumbersAndStoresUtcTimes(): void
    {
        $this->createTable();

        $result = (new ImportApplier($this->pdo))->apply(self::SAMPLE);

        self::assertSame(36, $result->rows);
        self::assertSame(32, $result->created);
        self::assertSame(2, $result->skipped);
        self::assertSame(2, $result->conflicts);
        self::assertSame(32, $this->countRows());

        $row = $this->pdo->query(
            "SELECT first_name, last_name, to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS starts_at
             FROM enrolments WHERE email = 'user13@example.com'",
        )->fetch();
        self::assertSame(['first_name' => 'Sofia', 'last_name' => "O'Brien", 'starts_at' => '2026-03-23 20:00:00'], $row);
        self::assertSame(0, (int) $this->pdo->query("SELECT count(*) FROM enrolments WHERE email LIKE 'user15@%'")->fetchColumn());
    }

    public function testRunningTheSameFileTwiceChangesNothing(): void
    {
        $this->createTable();
        $applier = new ImportApplier($this->pdo);
        $applier->apply(self::SAMPLE);
        $before = $this->snapshot();

        $second = $applier->apply(self::SAMPLE);

        self::assertSame(0, $second->created);
        self::assertSame(0, $second->updated);
        self::assertSame(32, $second->unchanged);
        self::assertSame($before, $this->snapshot());
    }

    public function testAFailureHalfWayLeavesNothingBehind(): void
    {
        $this->createTable();
        $this->pdo->exec("ALTER TABLE enrolments ADD CONSTRAINT no_boom CHECK (last_name <> 'Boom')");
        $path = $this->file([
            self::row('a@example.com'),
            self::row('b@example.com'),
            self::row('c@example.com'),
            self::row('d@example.com', 'Boom'),
            self::row('e@example.com'),
        ]);

        try {
            (new ImportApplier($this->pdo, $this->log(), 2))->apply($path);
            self::fail('The import should have failed');
        } catch (\PDOException) {
            self::assertSame(0, $this->countRows());
            self::assertFalse($this->pdo->inTransaction());
        }

        $entries = $this->logEntries();
        self::assertCount(1, $entries);
        self::assertSame('failed', $entries[0]['status']);
        self::assertSame('0ba22bdb', $entries[0]['batch_origin']);
    }

    public function testASecondImportIsRefusedWhileAnotherHoldsTheLock(): void
    {
        $this->createTable();
        $other = $this->newConnection();
        $other->beginTransaction();
        $other->query('SELECT pg_advisory_xact_lock(' . \EnrolmentSync\Database\ImportLock::KEY . ')');

        try {
            (new ImportApplier($this->pdo, $this->log()))->apply(self::SAMPLE);
            self::fail('The import should have been refused');
        } catch (ImportBusyException $e) {
            self::assertStringContainsString('Another import is running', $e->getMessage());
        }
        self::assertSame(0, $this->countRows());
        self::assertSame('busy', $this->logEntries()[0]['status']);

        $other->rollBack();

        self::assertSame(32, (new ImportApplier($this->pdo))->apply(self::SAMPLE)->created);
    }

    public function testAMissingTableIsExplained(): void
    {
        try {
            (new ImportApplier($this->pdo))->apply(self::SAMPLE);
            self::fail('The import should have been refused');
        } catch (ImportException $e) {
            self::assertStringContainsString('create-schema', $e->getMessage());
            self::assertFalse($this->pdo->inTransaction());
        }
    }

    public function testAnUnreadableFileFailsBeforeAnyTransactionStarts(): void
    {
        $this->createTable();

        try {
            (new ImportApplier($this->pdo))->apply('/no/such/file.csv');
            self::fail('The import should have failed');
        } catch (CsvException) {
            self::assertFalse($this->pdo->inTransaction());
        }
    }

    public function testASuccessfulImportWritesOneLogLine(): void
    {
        $this->createTable();

        (new ImportApplier($this->pdo, $this->log()))->apply(self::SAMPLE);

        $entries = $this->logEntries();
        self::assertCount(1, $entries);
        self::assertSame('applied', $entries[0]['status']);
        self::assertSame('0ba22bdb', $entries[0]['batch_origin']);
        self::assertSame('enrolments_sample.csv', $entries[0]['file']);
        self::assertSame(32, $entries[0]['created']);
        self::assertSame(36, $entries[0]['rows']);
    }

    public function testTheResultDoesNotDependOnTheWriteBatchSize(): void
    {
        foreach ([1, 3, 500] as $size) {
            $this->pdo->exec('DROP TABLE IF EXISTS enrolments');
            $this->createTable();

            $result = (new ImportApplier($this->pdo, null, $size))->apply(self::SAMPLE);

            self::assertSame(32, $result->created, "write batch $size");
            self::assertSame(32, $this->countRows(), "write batch $size");
        }
    }
}
