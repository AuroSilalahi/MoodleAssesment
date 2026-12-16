<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Database\ImportLock;
use EnrolmentSync\Tests\DatabaseTestCase;

final class ImportLockTest extends DatabaseTestCase
{
    public function testOnlyOneConnectionCanHoldTheLock(): void
    {
        $first = $this->newConnection();
        $second = $this->newConnection();

        $first->beginTransaction();
        self::assertTrue((new ImportLock($first))->tryAcquire());

        $second->beginTransaction();
        self::assertFalse((new ImportLock($second))->tryAcquire());
        $second->rollBack();

        $first->commit();

        $second->beginTransaction();
        self::assertTrue((new ImportLock($second))->tryAcquire());
        $second->rollBack();
    }

    public function testTheLockIsReleasedWhenTheTransactionRollsBack(): void
    {
        $first = $this->newConnection();
        $second = $this->newConnection();

        $first->beginTransaction();
        (new ImportLock($first))->tryAcquire();
        $first->rollBack();

        $second->beginTransaction();
        self::assertTrue((new ImportLock($second))->tryAcquire());
        $second->rollBack();
    }
}
