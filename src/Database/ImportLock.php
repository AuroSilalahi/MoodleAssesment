<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class ImportLock
{
    public const KEY = 726011001;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Must be called inside a transaction: the lock is released when it commits or rolls back. */
    public function tryAcquire(): bool
    {
        $statement = $this->pdo->prepare('SELECT CASE WHEN pg_try_advisory_xact_lock(CAST(:key AS bigint)) THEN 1 ELSE 0 END');
        $statement->execute(['key' => self::KEY]);

        return (int) $statement->fetchColumn() === 1;
    }
}
