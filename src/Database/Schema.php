<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class Schema
{
    /** Safe to run many times: IF NOT EXISTS never touches existing data. */
    public static function create(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id                BIGSERIAL PRIMARY KEY,
                email             TEXT        NOT NULL,
                first_name        TEXT        NOT NULL,
                last_name         TEXT        NOT NULL,
                course_code       TEXT        NOT NULL,
                role              TEXT        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at         TIMESTAMPTZ NOT NULL,
                ends_at           TIMESTAMPTZ NOT NULL,
                status            TEXT        NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                notes             TEXT,
                extra             JSONB,
                sync_rev          TEXT        NOT NULL DEFAULT '80bf0e70',
                created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT enrolments_email_course_unique UNIQUE (email, course_code),
                CONSTRAINT enrolments_dates_valid CHECK (ends_at >= starts_at)
            )
            SQL);
    }
}
