<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Tests\DatabaseTestCase;

final class DiffClassifierTest extends DatabaseTestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes,campus,zone';

    private const FILE_DEFAULTS = [
        'email' => 'a@example.com',
        'first_name' => 'Ann',
        'last_name' => 'Lee',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-10T08:00:00',
        'notes' => '',
        'campus' => '',
        'zone' => '',
    ];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @param array<string, string> $changes */
    private static function fileRow(array $changes = []): string
    {
        return implode(',', [...self::FILE_DEFAULTS, ...$changes]);
    }

    /**
     * @param list<string> $rows
     * @return list<PlannedRow>
     */
    private function plan(array $rows, int $batchSize = 500): array
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, self::HEADER . "\n" . implode("\n", $rows) . "\n");
        $this->tempFiles[] = $path;

        return iterator_to_array(ImportPlanner::forConnection($this->pdo, $batchSize)->plan($path), false);
    }

    /**
     * @param list<PlannedRow> $planned
     * @return list<string>
     */
    private static function labels(array $planned): array
    {
        return array_map(
            static fn (PlannedRow $p): string => "{$p->outcome->line}:{$p->outcome->action->value}:{$p->outcome->reason->value}",
            $planned,
        );
    }

    public function testAMissingTableIsTreatedAsAnEmptyDatabaseAndIsNotCreated(): void
    {
        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:create:ok'], self::labels($planned));
        self::assertNull($this->pdo->query("SELECT to_regclass('enrolments')")->fetchColumn());
    }

    public function testAnEnrolmentThatIsNotStoredIsCreated(): void
    {
        $this->createTable();

        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:create:ok'], self::labels($planned));
        self::assertNotNull($planned[0]->row);
    }

    public function testAnIdenticalEnrolmentIsUnchanged(): void
    {
        $this->createTable();
        $this->store();

        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:unchanged:ok'], self::labels($planned));
        self::assertNull($planned[0]->row);
    }

    public function testARoleChangeIsAnUpdateAndTheChangeIsShown(): void
    {
        $this->createTable();
        $this->store(['role' => 'teacher']);

        $planned = $this->plan([self::fileRow(['role' => 'student'])]);

        self::assertSame(['1:update:ok'], self::labels($planned));
        self::assertSame(['role' => ['from' => 'teacher', 'to' => 'student']], $planned[0]->changes);
        self::assertSame('role: teacher -> student', $planned[0]->outcome->message);
        self::assertNotNull($planned[0]->row);
    }

    public function testANewerSourceTimeAloneIsAnUpdate(): void
    {
        $this->createTable();
        $this->store(['source_updated_at' => '2026-02-05 08:00:00']);

        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:update:ok'], self::labels($planned));
        self::assertSame(['source_updated_at'], array_keys($planned[0]->changes));
        self::assertSame('2026-02-04T19:00:00Z', $planned[0]->changes['source_updated_at']['from']);
    }

    public function testAnEqualSourceTimeLetsTheFileWin(): void
    {
        $this->createTable();
        $this->store(['last_name' => 'Smith']);

        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:update:ok'], self::labels($planned));
        self::assertSame(['last_name' => ['from' => 'Smith', 'to' => 'Lee']], $planned[0]->changes);
    }

    public function testAnOlderFileRowIsStaleAndNothingIsWritten(): void
    {
        $this->createTable();
        $this->store(['source_updated_at' => '2026-02-20 08:00:00', 'role' => 'teacher']);

        $planned = $this->plan([self::fileRow(['role' => 'student'])]);

        self::assertSame(['1:skip:stale_source'], self::labels($planned));
        self::assertNull($planned[0]->row);
        self::assertStringContainsString('2026-02-09T19:00:00Z', $planned[0]->outcome->message);
        self::assertStringContainsString('2026-02-19T19:00:00Z', $planned[0]->outcome->message);
    }

    public function testNotesAndExtraColumnsAreCompared(): void
    {
        $this->createTable();
        $this->store(['notes' => 'Old', 'extra' => '{"campus": "A"}']);

        $planned = $this->plan([self::fileRow(['notes' => 'New', 'campus' => 'B'])]);

        self::assertSame(['1:update:ok'], self::labels($planned));
        self::assertSame(['notes', 'extra'], array_keys($planned[0]->changes));
        self::assertSame('{"campus":"A"}', $planned[0]->changes['extra']['from']);
        self::assertSame('{"campus":"B"}', $planned[0]->changes['extra']['to']);
    }

    public function testTheOrderOfExtraColumnsDoesNotMatter(): void
    {
        $this->createTable();
        $this->store(['notes' => 'Same', 'extra' => '{"zone": "2", "campus": "1"}']);

        $planned = $this->plan([self::fileRow(['notes' => 'Same', 'campus' => '1', 'zone' => '2'])]);

        self::assertSame(['1:unchanged:ok'], self::labels($planned));
    }

    public function testRemovingNotesInTheFileIsAnUpdate(): void
    {
        $this->createTable();
        $this->store(['notes' => 'Something']);

        $planned = $this->plan([self::fileRow()]);

        self::assertSame(['1:update:ok'], self::labels($planned));
        self::assertSame(['notes' => ['from' => 'Something', 'to' => null]], $planned[0]->changes);
        self::assertSame('notes: Something -> (empty)', $planned[0]->outcome->message);
    }

    public function testRowsMissingFromTheFileAreLeftAloneAndNothingIsWritten(): void
    {
        $this->createTable();
        $this->store(['email' => 'a@example.com']);
        $this->store(['email' => 'b@example.com']);

        $this->plan([self::fileRow(['email' => 'a@example.com', 'last_name' => 'Smith'])]);

        self::assertSame(2, $this->countRows());
        $last = $this->pdo->query("SELECT last_name FROM enrolments WHERE email = 'a@example.com'")->fetchColumn();
        self::assertSame('Lee', $last);
    }

    public function testRowsDecidedInTheFileKeepTheirPlaceAndReason(): void
    {
        $this->createTable();

        $planned = $this->plan([
            self::fileRow(['email' => 'a@example.com']),
            self::fileRow(['email' => 'not-an-email']),
            self::fileRow(['email' => 'a@example.com']),
            self::fileRow(['email' => 'b@example.com']),
        ]);

        self::assertSame(
            ['1:create:ok', '2:skip:invalid_email', '3:skip:duplicate_in_file', '4:create:ok'],
            self::labels($planned),
        );
        self::assertNull($planned[1]->row);
    }

    public function testTheResultDoesNotDependOnTheBatchSize(): void
    {
        $this->createTable();
        $rows = [];
        $expected = [];
        for ($i = 1; $i <= 24; $i++) {
            $email = "user$i@example.com";
            $rows[] = self::fileRow(['email' => $email]);
            [$stored, $label] = match ($i % 4) {
                0 => [null, 'create:ok'],
                1 => ['2026-02-10 08:00:00', 'unchanged:ok'],
                2 => ['2026-02-09 08:00:00', 'update:ok'],
                3 => ['2026-02-11 08:00:00', 'skip:stale_source'],
            };
            if ($stored !== null) {
                $this->store(['email' => $email, 'source_updated_at' => $stored]);
            }
            $expected[] = "$i:$label";
        }
        $rows[] = self::fileRow(['email' => 'broken@@example.com']);
        $expected[] = '25:skip:invalid_email';

        foreach ([1, 3, 7, 24, 25, 500] as $batchSize) {
            self::assertSame($expected, self::labels($this->plan($rows, $batchSize)), "batch size $batchSize");
        }
    }

    public function testTheSampleFileAgainstAnEmptyDatabase(): void
    {
        $this->createTable();

        $planned = iterator_to_array(
            ImportPlanner::forConnection($this->pdo)->plan(__DIR__ . '/../../sample/enrolments_sample.csv'),
            false,
        );

        $byLabel = array_count_values(array_map(
            static fn (PlannedRow $p): string => "{$p->outcome->action->value}:{$p->outcome->reason->value}",
            $planned,
        ));
        ksort($byLabel);

        self::assertCount(36, $planned);
        self::assertSame([
            'conflict:role_conflict_in_file' => 2,
            'create:ok' => 32,
            'skip:invalid_email' => 1,
            'skip:missing_field' => 1,
        ], $byLabel);
        self::assertSame([5, 10, 15, 16], array_values(array_map(
            static fn (PlannedRow $p): int => $p->outcome->line,
            array_filter($planned, static fn (PlannedRow $p): bool => $p->outcome->action->value !== 'create'),
        )));
    }

    public function testAnUnreadableFileFailsAtOnce(): void
    {
        $this->expectException(CsvException::class);

        ImportPlanner::forConnection($this->pdo)->plan('/no/such/file.csv');
    }
}
