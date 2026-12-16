<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use PHPUnit\Framework\TestCase;

final class BinSyncTest extends TestCase
{
    /** @return array{int, string, string} */
    private function cli(string ...$args): array
    {
        $command = array_merge([PHP_BINARY, __DIR__ . '/../../bin/sync'], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertTrue(is_resource($process));

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testNoArgumentsPrintsUsageAndExitsWithTwo(): void
    {
        [$code, $out, $err] = $this->cli();

        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Usage:', $err);
    }

    public function testImportWithoutAFileExitsWithTwo(): void
    {
        [$code, , $err] = $this->cli('import', '--dry-run');

        self::assertSame(2, $code);
        self::assertStringContainsString('--file is required', $err);
    }

    public function testAMissingFileExitsWithOneAndNeedsNoDatabase(): void
    {
        [$code, $out, $err] = $this->cli('import', '--file', '/no/such/file.csv', '--dry-run', '--format=json');

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Error: File not found', $err);
    }

    public function testHelpExitsWithZero(): void
    {
        [$code, $out] = $this->cli('--help');

        self::assertSame(0, $code);
        self::assertStringContainsString('create-schema', $out);
    }
}
