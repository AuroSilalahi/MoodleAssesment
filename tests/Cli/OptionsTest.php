<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Cli\Options;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase
{
    public function testImportWithOnlyAFileUsesTheDefaults(): void
    {
        $options = Options::parse(['import', '--file', 'a.csv']);

        self::assertSame('import', $options->command);
        self::assertSame('a.csv', $options->file);
        self::assertFalse($options->dryRun);
        self::assertSame('text', $options->format);
    }

    public function testAllOptionsInTheirSeparateFormat(): void
    {
        $options = Options::parse(['import', '--file', 'a.csv', '--dry-run', '--format', 'json']);

        self::assertTrue($options->dryRun);
        self::assertSame('json', $options->format);
    }

    public function testAllOptionsInTheEqualsFormat(): void
    {
        $options = Options::parse(['import', '--format=json', '--dry-run', '--file=dir/a b.csv']);

        self::assertSame('dir/a b.csv', $options->file);
        self::assertTrue($options->dryRun);
        self::assertSame('json', $options->format);
    }

    public function testCreateSchemaTakesNoArguments(): void
    {
        self::assertSame('create-schema', Options::parse(['create-schema'])->command);
        $this->assertUsageError(['create-schema', '--file', 'a.csv'], 'create-schema takes no arguments');
    }

    public function testHelpIsRecognisedInEveryPlace(): void
    {
        self::assertSame('help', Options::parse(['--help'])->command);
        self::assertSame('help', Options::parse(['help'])->command);
        self::assertSame('help', Options::parse(['import', '--help'])->command);
        self::assertSame('help', Options::parse(['create-schema', '-h'])->command);
    }

    public function testNoCommandOrAnUnknownCommandIsAUsageError(): void
    {
        $this->assertUsageError([], 'No command');
        $this->assertUsageError(['export'], 'Unknown command: export');
    }

    public function testImportNeedsAFile(): void
    {
        $this->assertUsageError(['import'], '--file is required');
        $this->assertUsageError(['import', '--dry-run'], '--file is required');
        $this->assertUsageError(['import', '--file='], '--file is required');
    }

    public function testAnOptionWithoutAValueIsAUsageError(): void
    {
        $this->assertUsageError(['import', '--file'], 'needs a value');
        $this->assertUsageError(['import', '--file', 'a.csv', '--format'], 'needs a value');
    }

    public function testAnInvalidFormatIsAUsageError(): void
    {
        $this->assertUsageError(['import', '--file', 'a.csv', '--format=xml'], 'Invalid format "xml"');
        $this->assertUsageError(['import', '--file', 'a.csv', '--format='], 'Invalid format ""');
    }

    public function testUnknownOptionsAndStrayArgumentsAreUsageErrors(): void
    {
        $this->assertUsageError(['import', '--file', 'a.csv', '--force'], 'Unknown option: --force');
        $this->assertUsageError(['import', '--file', 'a.csv', 'extra'], 'Unexpected argument: extra');
    }

    public function testTheFileCannotBeGivenTwice(): void
    {
        $this->assertUsageError(['import', '--file', 'a.csv', '--file=b.csv'], 'more than once');
    }

    /** @param list<string> $args */
    private function assertUsageError(array $args, string $message): void
    {
        try {
            Options::parse($args);
            self::fail('Expected a usage error for: ' . implode(' ', $args));
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
