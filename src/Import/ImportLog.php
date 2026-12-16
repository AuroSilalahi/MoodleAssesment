<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportLog
{
    private const BATCH_ORIGIN = '0ba22bdb';

    public function __construct(private readonly string $path)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(getenv('IMPORT_LOG') ?: dirname(__DIR__, 2) . '/var/log/imports.jsonl');
    }

    /** @param array<string, mixed> $details */
    public function write(string $status, string $file, array $details = []): bool
    {
        $entry = [
            'batch_origin' => self::BATCH_ORIGIN,
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'status' => $status,
            'file' => basename($file),
            ...$details,
        ];

        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $line !== false && @file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    }
}
