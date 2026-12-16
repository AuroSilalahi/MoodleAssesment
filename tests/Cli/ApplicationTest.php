<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Database\ImportLock;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Tests\DatabaseTestCase;
use EnrolmentSync\Tests\TempDirectory;

final class ApplicationTest extends DatabaseTestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    /** @var list<string> */
    private array $tempFiles = [];
    private string $logDirectory = '';
    private int $connections = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDirectory = sys_get_temp_dir() . '/sync_cli_' . bin2hex(random_bytes(4));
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

    /**
     * @param list<string> $args
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function cli(array $args, ?\Closure $connect = null): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        $connect ??= function (): \PDO {
            $this->connections++;

            return $this->pdo;
        };

        $code = (new Application($connect, $out, $err, new ImportLog($this->logDirectory . '/imports.jsonl')))
            ->run(['bin/sync', ...$args]);

        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /** @param list<string> $rows */
    private function file(array $rows, string $header = self::HEADER): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $header . "\n" . implode("\n", $rows) . "\n");
        $this->tempFiles[] = $path;

        return $path;
    }

    private static function row(string $email, string $updated = '2026-02-10T08:00:00'): string
    {
        return "$email,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,$updated";
    }

    public function testDryRunJsonHasExactlyTheShapeFromTheBrief(): void
    {
        $this->createTable();

        [$code, $out, $err] = $this->cli(['import', '--file', $this->file([self::row('a@example.com')]), '--dry-run', '--format=json']);

        self::assertSame(0, $code);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}' . "\n", $out);
        self::assertSame('', $err);
    }

    public function testDryRunJsonOfTheSampleListsEveryRowInOrder(): void
    {
        $this->createTable();

        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);
        $data = json_decode($out, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(0, $code);
        self::assertSame(['rows'], array_keys($data));
        self::assertCount(36, $data['rows']);
        foreach ($data['rows'] as $i => $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
            self::assertSame($i + 1, $row['line']);
        }
        $actions = array_count_values(array_column($data['rows'], 'action'));
        self::assertSame(32, $actions['create']);
        self::assertSame(2, $actions['skip']);
        self::assertSame(2, $actions['conflict']);
    }

    public function testDryRunChangesNothingAndWorksOnAnEmptyDatabase(): void
    {
        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);

        self::assertSame(0, $code);
        self::assertCount(36, json_decode($out, true)['rows']);
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'enrolments'")->fetchColumn()
        );

        $this->createTable();
        $this->cli(['import', '--file', self::SAMPLE, '--dry-run']);
        self::assertSame(0, $this->countRows());
        self::assertFalse(is_file($this->logDirectory . '/imports.jsonl'));
    }

    public function testDryRunTextGivesCountsAndTheRowsThatNeedAttention(): void
    {
        $this->createTable();

        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE, '--dry-run']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Dry run: nothing was written', $out);
        self::assertStringContainsString('Rows: 36', $out);
        self::assertStringContainsString('create     32', $out);
        self::assertStringContainsString('Rows that need attention:', $out);
        self::assertStringContainsString('(invalid_email)', $out);
        self::assertStringContainsString('(role_conflict_in_file)', $out);
    }

    public function testTheRealImportStoresRowsAndASecondRunChangesNothing(): void
    {
        $this->createTable();

        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE, '--format=json']);
        $first = json_decode($out, true)['result'];

        self::assertSame(0, $code);
        self::assertSame(36, $first['rows']);
        self::assertSame(32, $first['created']);
        self::assertSame(32, $this->countRows());

        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE, '--format=json']);
        $second = json_decode($out, true)['result'];

        self::assertSame(0, $code);
        self::assertSame(0, $second['created']);
        self::assertSame(0, $second['updated']);
        self::assertSame(32, $second['unchanged']);
        self::assertSame(32, $this->countRows());
    }

    public function testTheRealImportInTextFormatShowsASummary(): void
    {
        $this->createTable();

        [$code, $out] = $this->cli(['import', '--file', self::SAMPLE]);

        self::assertSame(0, $code);
        self::assertStringContainsString('Import finished: enrolments_sample.csv', $out);
        self::assertStringContainsString('Created:   32', $out);
        self::assertStringContainsString('Conflicts: 2', $out);
    }

    public function testAMissingFileFailsBeforeConnectingToTheDatabase(): void
    {
        [$code, $out, $err] = $this->cli(['import', '--file', '/no/such/file.csv', '--dry-run', '--format=json']);

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Error: File not found or not readable', $err);
        self::assertSame(0, $this->connections);
    }

    public function testAFileWithoutRequiredColumnsIsRefusedWithTheirNames(): void
    {
        $file = $this->file(['a@example.com,Ann'], 'email,first_name');

        [$code, $out, $err] = $this->cli(['import', '--file', $file, '--dry-run', '--format=json']);

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Missing required column(s): last_name, course_code', $err);
        self::assertSame(0, $this->connections);
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'csv');
        $this->tempFiles[] = $file;

        [$code, , $err] = $this->cli(['import', '--file', $file]);

        self::assertSame(1, $code);
        self::assertStringContainsString('The file is empty', $err);
    }

    public function testUsageErrorsExitWithTwoAndPrintNothingOnStdout(): void
    {
        foreach ([[], ['bogus'], ['import'], ['import', '--file', 'a.csv', '--format=xml'], ['import', '--nope']] as $args) {
            [$code, $out, $err] = $this->cli($args);

            self::assertSame(2, $code, implode(' ', $args));
            self::assertSame('', $out);
            self::assertStringContainsString('Usage:', $err);
        }
        self::assertSame(0, $this->connections);
    }

    public function testHelpGoesToStdoutAndExitsWithZero(): void
    {
        [$code, $out, $err] = $this->cli(['--help']);

        self::assertSame(0, $code);
        self::assertStringContainsString('php bin/sync import --file <csv>', $out);
        self::assertSame('', $err);
    }

    public function testABusyImportExitsWithThree(): void
    {
        $this->createTable();
        $other = $this->newConnection();
        $other->beginTransaction();
        $other->query('SELECT pg_advisory_xact_lock(' . ImportLock::KEY . ')');

        [$code, $out, $err] = $this->cli(['import', '--file', self::SAMPLE]);

        self::assertSame(3, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Another import is running', $err);
        self::assertSame(0, $this->countRows());

        $other->rollBack();
    }

    public function testAMissingTableIsExplainedAndExitsWithOne(): void
    {
        [$code, $out, $err] = $this->cli(['import', '--file', self::SAMPLE]);

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('php bin/sync create-schema', $err);
    }

    public function testADatabaseThatCannotBeReachedExitsWithOneWithoutAStackTrace(): void
    {
        $connect = static function (): \PDO {
            throw new \PDOException('SQLSTATE[08006] connection refused');
        };

        [$code, $out, $err] = $this->cli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json'], $connect);

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Database error: SQLSTATE[08006]', $err);
        self::assertSame(1, substr_count($err, "\n"));
    }

    public function testExtraColumnsAreWarnedAboutButNotNotes(): void
    {
        $this->createTable();
        $withNotes = $this->file([self::row('a@example.com') . ',hello'], self::HEADER . ',notes');
        $withExtra = $this->file([self::row('a@example.com') . ',hello,x'], self::HEADER . ',notes,Dept Code');

        [, , $err] = $this->cli(['import', '--file', $withNotes, '--dry-run']);
        self::assertSame('', $err);

        [$code, $out, $err] = $this->cli(['import', '--file', $withExtra, '--dry-run', '--format=json']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Warning: extra columns', $err);
        self::assertStringContainsString('dept_code', $err);
        self::assertStringNotContainsString('notes', $err);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}' . "\n", $out);
    }

    public function testCreateSchemaIsSafeToRunTwice(): void
    {
        [$code, $out] = $this->cli(['create-schema']);
        self::assertSame(0, $code);
        self::assertSame("Schema is ready.\n", $out);

        [$code] = $this->cli(['create-schema']);
        self::assertSame(0, $code);
        self::assertSame(0, $this->countRows());
    }
}
