<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Tests\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ImportLogTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/sync_log_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->directory);
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $path): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
    }

    public function testEveryEntryIsOneJsonLineWithTheBatchOrigin(): void
    {
        $path = $this->directory . '/nested/imports.jsonl';
        $log = new ImportLog($path);

        self::assertTrue($log->write('applied', '/some/dir/enrolments.csv', ['created' => 3]));
        self::assertTrue($log->write('failed', 'other.csv', ['error' => 'boom']));

        [$first, $second] = $this->entries($path);
        self::assertSame('0ba22bdb', $first['batch_origin']);
        self::assertSame('0ba22bdb', $second['batch_origin']);
        self::assertSame('applied', $first['status']);
        self::assertSame('enrolments.csv', $first['file']);
        self::assertSame(3, $first['created']);
        self::assertSame('boom', $second['error']);
        self::assertSame(1, preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $first['time']));
    }

    public function testAnUnwritableLocationReturnsFalseInsteadOfThrowing(): void
    {
        self::assertFalse((new ImportLog('/proc/no/such/place/imports.jsonl'))->write('applied', 'a.csv'));
    }

    public function testInvalidTextInAMessageDoesNotLoseTheEntry(): void
    {
        $path = $this->directory . '/imports.jsonl';

        self::assertTrue((new ImportLog($path))->write('failed', 'a.csv', ['error' => "bad \xB1 byte"]));
        self::assertSame('failed', $this->entries($path)[0]['status']);
    }
}
