<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class StoredEnrolment
{
    /** @param array<string, string>|null $extra */
    public function __construct(
        public readonly string $email,
        public readonly string $courseCode,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $role,
        public readonly string $status,
        public readonly int $startsAt,
        public readonly int $endsAt,
        public readonly int $sourceUpdatedAt,
        public readonly ?string $notes,
        public readonly ?array $extra,
    ) {
    }
}
