<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** A row that passed validation, with every value cleaned. Timestamps are in UTC. */
final class ValidRow
{
    /** @param array<string, string>|null $extra values of unknown columns */
    public function __construct(
        public readonly int $line,
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $courseCode,
        public readonly string $role,
        public readonly string $status,
        public readonly \DateTimeImmutable $startsAt,
        public readonly \DateTimeImmutable $endsAt,
        public readonly \DateTimeImmutable $sourceUpdatedAt,
        public readonly ?string $notes,
        public readonly ?array $extra,
    ) {
    }
}
