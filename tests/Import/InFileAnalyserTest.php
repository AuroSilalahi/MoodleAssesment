<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\InFileAnalyser;
use EnrolmentSync\Import\RowOutcome;
use EnrolmentSync\Import\ValidRow;
use PHPUnit\Framework\TestCase;

final class InFileAnalyserTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    private static function row(string $email, string $course, string $role, string $updated = '2026-02-10T08:00:00'): string
    {
        return "$email,Ann,Lee,$course,$role,2026-03-11T09:00:00,2026-11-11T17:00:00,active,$updated";
    }

    /** @param list<string> $rows */
    private function fileWith(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, self::HEADER . "\n" . implode("\n", $rows) . "\n");
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * One short label per row, in the order the analyser gives them.
     *
     * @param list<string> $rows
     * @return list<string>
     */
    private function labels(array $rows): array
    {
        $labels = [];
        foreach ((new InFileAnalyser())->analyse($this->fileWith($rows)) as $result) {
            $labels[] = $result instanceof ValidRow
                ? "{$result->line}:survives"
                : "{$result->line}:{$result->action->value}:{$result->reason->value}";
        }

        return $labels;
    }

    public function testRowsWithNothingInCommonAllSurvive(): void
    {
        self::assertSame(['1:survives', '2:survives', '3:survives'], $this->labels([
            self::row('a@example.com', 'CS101', 'student'),
            self::row('b@example.com', 'CS101', 'student'),
            self::row('a@example.com', 'CS102', 'student'),
        ]));
    }

    public function testALaterRowWithTheSameTimeIsADuplicate(): void
    {
        self::assertSame(['1:survives', '2:skip:duplicate_in_file'], $this->labels([
            self::row('a@example.com', 'CS101', 'student', '2026-02-10T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-10T08:00:00'),
        ]));
    }

    public function testALaterOlderRowIsStale(): void
    {
        self::assertSame(['1:survives', '2:skip:stale_source'], $this->labels([
            self::row('a@example.com', 'CS101', 'student', '2026-02-10T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-05T08:00:00'),
        ]));
    }

    public function testALaterNewerRowIsStillADuplicateBecauseTheFirstOccurrenceWins(): void
    {
        self::assertSame(['1:survives', '2:skip:duplicate_in_file'], $this->labels([
            self::row('a@example.com', 'CS101', 'student', '2026-02-10T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-20T08:00:00'),
        ]));
    }

    public function testEveryLaterRowIsComparedWithTheFirstOne(): void
    {
        self::assertSame(['1:survives', '2:skip:stale_source', '3:skip:duplicate_in_file', '4:skip:stale_source'], $this->labels([
            self::row('a@example.com', 'CS101', 'student', '2026-02-10T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-05T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-12T08:00:00'),
            self::row('a@example.com', 'CS101', 'student', '2026-02-09T08:00:00'),
        ]));
    }

    public function testDifferentRolesInTheSameCourseConflictForEveryRow(): void
    {
        self::assertSame(
            ['1:conflict:role_conflict_in_file', '2:conflict:role_conflict_in_file', '3:conflict:role_conflict_in_file'],
            $this->labels([
                self::row('a@example.com', 'ENG120', 'student'),
                self::row('a@example.com', 'ENG120', 'teacher'),
                self::row('a@example.com', 'ENG120', 'student'), // a repeat inside a conflict is a conflict too
            ]),
        );
    }

    public function testAConflictInOneCourseDoesNotAffectAnotherCourse(): void
    {
        self::assertSame(['1:conflict:role_conflict_in_file', '2:conflict:role_conflict_in_file', '3:survives'], $this->labels([
            self::row('a@example.com', 'ENG120', 'student'),
            self::row('a@example.com', 'ENG120', 'teacher'),
            self::row('a@example.com', 'MAT101', 'teacher'),
        ]));
    }

    public function testARejectedRowTakesNoPartInTheChecks(): void
    {
        self::assertSame(['1:survives', '2:skip:bad_date', '3:skip:duplicate_in_file'], $this->labels([
            self::row('a@example.com', 'CS101', 'student'),
            self::row('a@example.com', 'CS101', 'teacher', 'not a date'), // would be a conflict if it were valid
            self::row('a@example.com', 'CS101', 'student'),
        ]));
    }

    public function testEmailAndCourseAreComparedAfterCleaning(): void
    {
        self::assertSame(['1:survives', '2:skip:duplicate_in_file'], $this->labels([
            self::row('ann@example.com', 'CS101', 'student'),
            self::row('  ANN@Example.COM ', 'cs101', 'Student'),
        ]));
    }

    public function testMessagesNameTheLineOfTheWinningRow(): void
    {
        $results = iterator_to_array((new InFileAnalyser())->analyse($this->fileWith([
            self::row('a@example.com', 'CS101', 'student'),
            self::row('b@example.com', 'CS101', 'student'),
            self::row('b@example.com', 'CS101', 'student'),
        ])), false);

        self::assertInstanceOf(RowOutcome::class, $results[2]);
        self::assertStringContainsString('line 2', $results[2]->message);
    }

    public function testEveryRowGetsExactlyOneResultInFileOrder(): void
    {
        $lines = [];
        foreach ((new InFileAnalyser())->analyse($this->fileWith([
            self::row('a@example.com', 'CS101', 'student'),
            self::row('not-an-email', 'CS101', 'student'),
            self::row('a@example.com', 'CS101', 'student'),
            self::row('c@example.com', 'CS101', 'teacher'),
        ])) as $result) {
            $lines[] = $result->line;
        }

        self::assertSame([1, 2, 3, 4], $lines);
    }

    public function testAnUnreadableFileFailsImmediately(): void
    {
        $this->expectException(CsvException::class);

        (new InFileAnalyser())->analyse('/no/such/file.csv'); // not iterated: it must throw on the call itself
    }

    public function testTheSampleFile(): void
    {
        $byLine = [];
        foreach ((new InFileAnalyser())->analyse(__DIR__ . '/../../sample/enrolments_sample.csv') as $result) {
            $byLine[$result->line] = $result instanceof ValidRow
                ? 'survives'
                : $result->action->value . ':' . $result->reason->value;
        }

        self::assertCount(36, $byLine);
        self::assertSame('skip:invalid_email', $byLine[5]);
        self::assertSame('skip:missing_field', $byLine[10]);
        self::assertSame('conflict:role_conflict_in_file', $byLine[15]);
        self::assertSame('conflict:role_conflict_in_file', $byLine[16]);
        self::assertCount(32, array_filter($byLine, static fn (string $v): bool => $v === 'survives'));
    }
}
