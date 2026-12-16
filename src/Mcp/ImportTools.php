<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use Closure;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\ImportApplier;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\PreviewSummary;
use PDO;

final class ImportTools
{
    private const MAX_LISTED = 50;

    /** @var array<string, array{path: string, hash: string}> */
    private array $tokens = [];
    private readonly string $root;

    /** @param Closure(): PDO $connect */
    public function __construct(
        private readonly Closure $connect,
        string $root,
        private readonly ?ImportLog $log = null,
    ) {
        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new \InvalidArgumentException("Import folder does not exist: $root");
        }
        $this->root = $realRoot;
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $file = ['type' => 'string', 'description' => 'Path of the CSV file, inside the folder the server is allowed to read.'];

        return [
            [
                'name' => 'preview_import',
                'description' => 'Check a CSV file against the database and show what an import would do. Changes nothing. '
                    . 'Returns a token that apply_import needs for the same file.',
                'inputSchema' => ['type' => 'object', 'properties' => ['file' => $file], 'required' => ['file']],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Import the CSV file into the database. Refuses to run without the token that preview_import '
                    . 'returned for this same, unchanged file. A token works once.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => $file,
                        'token' => ['type' => 'string', 'description' => 'The token returned by preview_import for this file.'],
                    ],
                    'required' => ['file', 'token'],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws ToolException
     */
    public function call(string $name, array $arguments): array
    {
        return match ($name) {
            'preview_import' => $this->preview($this->path($arguments)),
            'apply_import' => $this->apply($this->path($arguments), $this->text($arguments, 'token')),
            default => throw new ToolException("Unknown tool: $name"),
        };
    }

    /** @return array<string, mixed> */
    private function preview(string $path): array
    {
        $plan = ImportPlanner::forConnection(($this->connect)())->plan($path);
        $listed = [];
        $attention = 0;

        $watched = (static function () use ($plan, &$listed, &$attention): \Generator {
            foreach ($plan as $planned) {
                $outcome = $planned->outcome;
                if (in_array($outcome->action, [Action::Update, Action::Skip, Action::Conflict], true)) {
                    $attention++;
                    if (count($listed) < self::MAX_LISTED) {
                        $listed[] = [
                            'line' => $outcome->line,
                            'action' => $outcome->action->value,
                            'reason' => $outcome->reason->value,
                            'message' => $outcome->message,
                        ];
                    }
                }
                yield $planned;
            }
        })();
        /** @var \Generator<int, PlannedRow> $watched */
        $summary = PreviewSummary::fromPlan($watched);

        $unknown = array_values(array_diff((new CsvReader($path))->unknownColumns(), ['notes']));
        $token = bin2hex(random_bytes(16));
        $this->tokens[$token] = ['path' => $path, 'hash' => $this->hash($path)];

        return [
            'token' => $token,
            'file' => $path,
            'summary' => $summary->toArray(),
            'unknown_columns' => $unknown,
            'rows_listed' => count($listed),
            'rows_needing_attention' => $attention,
            'rows' => $listed,
            'next' => 'Nothing was changed. To import this file, call apply_import with this token.',
        ];
    }

    /** @return array<string, mixed> */
    private function apply(string $path, string $token): array
    {
        $issued = $this->tokens[$token] ?? null;

        if ($issued === null) {
            throw new ToolException('Unknown or already used token. Run preview_import for this file first.');
        }
        if ($issued['path'] !== $path) {
            throw new ToolException('This token was issued for a different file. Run preview_import for this file.');
        }
        if ($issued['hash'] !== $this->hash($path)) {
            throw new ToolException('The file changed after the preview. Run preview_import again.');
        }

        $result = (new ImportApplier(($this->connect)(), $this->log ?? ImportLog::fromEnvironment()))->apply($path);
        unset($this->tokens[$token]);

        return ['result' => $result->toArray()];
    }

    /** @param array<string, mixed> $arguments */
    private function path(array $arguments): string
    {
        $given = $this->text($arguments, 'file');
        $real = realpath($given);

        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new ToolException("File not found or not readable: $given");
        }
        if (!str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)) {
            throw new ToolException('This file is outside the folder the server may read.');
        }

        return $real;
    }

    /** @param array<string, mixed> $arguments */
    private function text(array $arguments, string $name): string
    {
        $value = $arguments[$name] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ToolException("Argument \"$name\" is required and must be a text value.");
        }

        return $value;
    }

    private function hash(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new ToolException("File not readable: $path");
        }

        return $hash;
    }
}
