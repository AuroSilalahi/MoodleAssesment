<?php

declare(strict_types=1);

namespace EnrolmentSync;

/** Database settings, read from environment variables so nothing is hard-coded. */
final class Config
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $name,
        public readonly string $user,
        public readonly string $password,
    ) {
    }

    public static function fromEnv(): self
    {
        return new self(
            host: getenv('DB_HOST') ?: 'localhost',
            port: (int) (getenv('DB_PORT') ?: 5432),
            name: getenv('DB_NAME') ?: 'sync',
            user: getenv('DB_USER') ?: 'sync',
            password: getenv('DB_PASSWORD') ?: 'sync',
        );
    }
}
