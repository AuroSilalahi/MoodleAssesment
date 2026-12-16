<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\ImportApplier;
use EnrolmentSync\Import\ImportBusyException;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\ImportResult;
use InvalidArgumentException;
use PDO;
use PDOException;

final class Application
{
    public const EXIT_OK = 0;
    public const EXIT_FAILED = 1;
    public const EXIT_USAGE = 2;
    public const EXIT_BUSY = 3;

    private const MAX_LISTED = 50;

    private const USAGE = <<<'TXT'
        Usage:
          php bin/sync import --file <csv> [--dry-run] [--format=json|text]
          php bin/sync create-schema

        Options for import:
          --file <csv>        CSV file to import (required)
          --dry-run           show what would happen, change nothing
          --format=json|text  output format (default: text)

        Exit codes: 0 ok, 1 failed, 2 wrong usage, 3 another import is running
        TXT;

    /**
     * @param Closure(): PDO $connect
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private readonly Closure $connect,
        private $out,
        private $err,
        private readonly ?ImportLog $log = null,
    ) {
    }

    /** @param list<string> $argv the full argv, script name first */
    public function run(array $argv): int
    {
        try {
            $options = Options::parse(array_slice($argv, 1));

            return match ($options->command) {
                'help' => $this->help(),
                'create-schema' => $this->createSchema(),
                default => $this->import($options),
            };
        } catch (InvalidArgumentException $e) {
            $this->write($this->err, 'Error: ' . $e->getMessage() . "\n\n" . self::USAGE . "\n");

            return self::EXIT_USAGE;
        } catch (ImportBusyException $e) {
            $this->write($this->err, 'Error: ' . $e->getMessage() . "\n");

            return self::EXIT_BUSY;
        } catch (CsvException | ImportException $e) {
            $this->write($this->err, 'Error: ' . $e->getMessage() . "\n");

            return self::EXIT_FAILED;
        } catch (PDOException $e) {
            $this->write($this->err, 'Database error: ' . $e->getMessage() . "\n");

            return self::EXIT_FAILED;
        } catch (\Throwable $e) {
            $this->write($this->err, 'Unexpected error: ' . $e->getMessage() . "\n");

            return self::EXIT_FAILED;
        }
    }

    private function help(): int
    {
        $this->write($this->out, self::USAGE . "\n");

        return self::EXIT_OK;
    }

    private function createSchema(): int
    {
        Schema::create(($this->connect)());
        $this->write($this->out, "Schema is ready.\n");

        return self::EXIT_OK;
    }

    private function import(Options $options): int
    {
        $file = (string) $options->file;

        $this->warnAboutUnknownColumns($file);

        $pdo = ($this->connect)();

        if ($options->dryRun) {
            $options->format === 'json' ? $this->dryRunJson($pdo, $file) : $this->dryRunText($pdo, $file);

            return self::EXIT_OK;
        }

        $result = (new ImportApplier($pdo, $this->log ?? ImportLog::fromEnvironment()))->apply($file);

        $this->write(
            $this->out,
            $options->format === 'json'
                ? json_encode(['result' => $result->toArray()]) . "\n"
                : $this->resultText($file, $result)
        );

        return self::EXIT_OK;
    }

    private function warnAboutUnknownColumns(string $file): void
    {
        $reader = new CsvReader($file);
        $unknown = array_values(array_diff($reader->unknownColumns(), ['notes']));
        unset($reader);

        if ($unknown !== []) {
            $this->write(
                $this->err,
                'Warning: extra columns are kept in the "extra" field: ' . implode(', ', $unknown) . "\n"
            );
        }
    }

    private function dryRunJson(PDO $pdo, string $file): void
    {
        $buffer = $this->buffer();
        $this->write($buffer, '{"rows":[');

        $first = true;
        foreach (ImportPlanner::forConnection($pdo)->plan($file) as $planned) {
            $outcome = $planned->outcome;
            $this->write($buffer, ($first ? '' : ',') . json_encode([
                'line' => $outcome->line,
                'action' => $outcome->action->value,
                'reason' => $outcome->reason->value,
            ]));
            $first = false;
        }

        $this->write($buffer, "]}\n");
        $this->copy($buffer, $this->out);
    }

    private function dryRunText(PDO $pdo, string $file): void
    {
        $counts = array_fill_keys(array_map(static fn (Action $a): string => $a->value, Action::cases()), 0);
        $listed = [];
        $attention = 0;
        $rows = 0;

        foreach (ImportPlanner::forConnection($pdo)->plan($file) as $planned) {
            $outcome = $planned->outcome;
            $rows++;
            $counts[$outcome->action->value]++;

            if (in_array($outcome->action, [Action::Update, Action::Skip, Action::Conflict], true)) {
                $attention++;
                if (count($listed) < self::MAX_LISTED) {
                    $listed[] = sprintf(
                        '  line %d: %s (%s) %s',
                        $outcome->line,
                        $outcome->action->value,
                        $outcome->reason->value,
                        $outcome->message
                    );
                }
            }
        }

        $text = 'Dry run: nothing was written to the database.' . "\n"
            . 'File: ' . basename($file) . "\n"
            . "Rows: $rows\n";
        foreach ($counts as $action => $count) {
            $text .= sprintf("  %-10s %d\n", $action, $count);
        }
        if ($listed !== []) {
            $text .= "\nRows that need attention:\n" . implode("\n", array_map('rtrim', $listed)) . "\n";
            if ($attention > count($listed)) {
                $text .= sprintf("  ... and %d more\n", $attention - count($listed));
            }
        }

        $this->write($this->out, $text);
    }

    private function resultText(string $file, ImportResult $result): string
    {
        return 'Import finished: ' . basename($file) . "\n"
            . "Rows:      $result->rows\n"
            . "Created:   $result->created\n"
            . "Updated:   $result->updated\n"
            . "Unchanged: $result->unchanged\n"
            . "Skipped:   $result->skipped\n"
            . "Conflicts: $result->conflicts\n"
            . ($result->changedMeanwhile > 0
                ? "Changed by someone else while importing (left as they were): $result->changedMeanwhile\n"
                : '')
            . sprintf("Time:      %.2f seconds\n", $result->seconds);
    }

    /** @return resource */
    private function buffer()
    {
        $buffer = fopen('php://temp', 'w+b');
        if ($buffer === false) {
            throw new \RuntimeException('Could not create a temporary buffer.');
        }

        return $buffer;
    }

    /**
     * @param resource $from
     * @param resource $to
     */
    private function copy($from, $to): void
    {
        rewind($from);
        stream_copy_to_stream($from, $to);
        fclose($from);
    }

    /** @param resource $stream */
    private function write($stream, string $text): void
    {
        fwrite($stream, $text);
    }
}
