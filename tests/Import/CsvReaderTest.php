<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\CsvReader;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW = 'a@example.com,Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    private function csvFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    /** @return list<\EnrolmentSync\Import\CsvRow> */
    private function readAll(string $content): array
    {
        return iterator_to_array((new CsvReader($this->csvFile($content)))->rows(), false);
    }

    public function testReadsTheSampleFile(): void
    {
        $reader = new CsvReader(__DIR__ . '/../../sample/enrolments_sample.csv');
        $rows = iterator_to_array($reader->rows(), false);

        self::assertCount(36, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame('user1@example.com', $rows[0]->values['email']);
        self::assertSame('USER15@EXAMPLE.COM', $rows[15]->values['email']); // raw: not cleaned here
        self::assertSame(['notes'], $reader->unknownColumns());
    }

    public function testColumnsAreMatchedByNameNotPositionAndBomIsStripped(): void
    {
        $header = implode(',', array_reverse(explode(',', self::HEADER)));
        $row = implode(',', array_reverse(explode(',', self::ROW)));

        $rows = $this->readAll("\xEF\xBB\xBF" . $header . "\n" . $row . "\n");

        self::assertSame('a@example.com', $rows[0]->values['email']);
        self::assertSame('student', $rows[0]->values['role']);
    }

    public function testEmptyLinesAreSkippedAndNotCounted(): void
    {
        $rows = $this->readAll(self::HEADER . "\n" . self::ROW . "\n\n" . self::ROW . "\n");

        self::assertSame([1, 2], array_map(fn ($r) => $r->line, $rows));
    }

    public function testQuotedFieldWithLineBreakIsOneRow(): void
    {
        $content = self::HEADER . ",notes\n" . self::ROW . ",\"line one\nline two\"\n" . self::ROW . ",\n";

        $rows = $this->readAll($content);

        self::assertCount(2, $rows);
        self::assertSame("line one\nline two", $rows[0]->values['notes']);
        self::assertSame(2, $rows[1]->line);
    }

    public function testShortRowIsPaddedAndLongRowIsFlagged(): void
    {
        $rows = $this->readAll(self::HEADER . "\na@example.com,Ann\n" . self::ROW . ",extra\n");

        self::assertSame('', $rows[0]->values['last_name']);
        self::assertNull($rows[0]->problem);
        self::assertNotNull($rows[1]->problem);
    }

    public function testMissingRequiredColumnFailsTheWholeFile(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('role');

        new CsvReader($this->csvFile("email,first_name\na@example.com,Ann\n"));
    }

    public function testMissingFileFailsClearly(): void
    {
        $this->expectException(CsvException::class);

        new CsvReader('/no/such/file.csv');
    }
}
