<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Reads a CSV file one row at a time, so memory use does not depend on file size.
 * Columns are matched by header name, never by position.
 */
final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /** @var resource */
    private $handle;

    /** @var list<string> */
    private array $header;

    public function __construct(string $path)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CsvException("File not found or not readable: $path");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new CsvException("Could not open file: $path");
        }
        $this->handle = $handle;

        try {
            $this->header = $this->readHeader();
        } catch (CsvException $e) {
            fclose($this->handle);
            throw $e;
        }
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /** Header columns that are not part of the brief (for example "notes"). @return list<string> */
    public function unknownColumns(): array
    {
        return array_values(array_diff($this->header, self::REQUIRED_COLUMNS));
    }

    /**
     * Yields data rows, numbered from 1 (header excluded). Can be read once.
     *
     * @return \Generator<int, CsvRow>
     */
    public function rows(): \Generator
    {
        $line = 0;
        while (($fields = fgetcsv($this->handle, null, ',', '"', '')) !== false) {
            if ($fields === [null]) {
                continue; // completely empty line: ignored and not counted
            }
            $line++;
            yield $this->toRow($line, $fields);
        }
    }

    /** @return list<string> */
    private function readHeader(): array
    {
        do {
            $fields = fgetcsv($this->handle, null, ',', '"', '');
        } while ($fields === [null]);

        if ($fields === false) {
            throw new CsvException('The file is empty: no header row found.');
        }

        // Excel often writes an invisible byte-order mark at the very start of the file.
        $fields[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $fields[0]);

        $header = [];
        foreach ($fields as $i => $name) {
            $name = strtolower(trim((string) $name));
            $name = (string) preg_replace('/[\s\-]+/', '_', $name);
            if ($name === '') {
                $name = 'column_' . ($i + 1);
            }
            if (in_array($name, $header, true)) {
                throw new CsvException("Duplicate column in header: $name");
            }
            $header[] = $name;
        }

        $missing = array_diff(self::REQUIRED_COLUMNS, $header);
        if ($missing !== []) {
            throw new CsvException('Missing required column(s): ' . implode(', ', $missing));
        }

        return $header;
    }

    /** @param list<string|null> $fields */
    private function toRow(int $line, array $fields): CsvRow
    {
        $expected = count($this->header);
        $problem = null;

        if (count($fields) > $expected) {
            $problem = sprintf('Row has %d fields but the header has %d', count($fields), $expected);
            $fields = array_slice($fields, 0, $expected);
        } else {
            $fields = array_pad($fields, $expected, '');
        }

        return new CsvRow($line, array_combine($this->header, array_map('strval', $fields)), $problem);
    }
}
