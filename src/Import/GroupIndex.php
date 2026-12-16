<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Remembers, for every (email, course) pair seen in a file, which roles appeared and how many rows
 * are still to be handled. Each pair costs one small integer, so a big file stays within memory.
 *
 * The integer packs two things: the low 3 bits say which roles appeared, the rest counts the rows.
 */
final class GroupIndex
{
    private const ROLE_BITS = ['student' => 1, 'teacher' => 2, 'assistant' => 4];
    private const COUNT_SHIFT = 3;

    /** @var array<string, int> */
    private array $entries = [];

    public static function key(string $email, string $courseCode): string
    {
        return $email . "\0" . $courseCode; // NUL cannot appear in either value
    }

    public static function keyFor(ValidRow $row): string
    {
        return self::key($row->email, $row->courseCode);
    }


    public function add(string $key, string $role): void
    {
        $value = $this->entries[$key] ?? 0;
        $roles = ($value & 7) | self::ROLE_BITS[$role];
        $count = ($value >> self::COUNT_SHIFT) + 1;

        $this->entries[$key] = $roles | ($count << self::COUNT_SHIFT);
    }

    /** More than one different role for the same pair. */
    public function hasConflict(string $key): bool
    {
        $roles = ($this->entries[$key] ?? 0) & 7;

        return ($roles & ($roles - 1)) !== 0; // true when more than one bit is set
    }

    /** @return list<string> */
    public function roles(string $key): array
    {
        $bits = ($this->entries[$key] ?? 0) & 7;

        return array_keys(array_filter(self::ROLE_BITS, static fn (int $bit): bool => ($bits & $bit) !== 0));
    }

    /** Rows of this pair that have not been handled yet. */
    public function remaining(string $key): int
    {
        return ($this->entries[$key] ?? 0) >> self::COUNT_SHIFT;
    }

    /** One row of this pair has been handled. After the last one the pair is forgotten, freeing memory. */
    public function consume(string $key): void
    {
        $value = $this->entries[$key] ?? 0;
        $count = ($value >> self::COUNT_SHIFT) - 1;

        if ($count <= 0) {
            unset($this->entries[$key]);

            return;
        }

        $this->entries[$key] = ($value & 7) | ($count << self::COUNT_SHIFT);
    }
}
