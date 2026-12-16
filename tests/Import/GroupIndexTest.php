<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\GroupIndex;
use PHPUnit\Framework\TestCase;

final class GroupIndexTest extends TestCase
{
    public function testTheSameRoleRepeatedIsNotAConflict(): void
    {
        $index = new GroupIndex();
        $index->add('k', 'student');
        $index->add('k', 'student');

        self::assertFalse($index->hasConflict('k'));
        self::assertSame(['student'], $index->roles('k'));
        self::assertSame(2, $index->remaining('k'));
    }

    public function testTwoDifferentRolesAreAConflict(): void
    {
        $index = new GroupIndex();
        $index->add('k', 'teacher');
        $index->add('k', 'assistant');

        self::assertTrue($index->hasConflict('k'));
        self::assertSame(['teacher', 'assistant'], $index->roles('k'));
    }

    public function testPairsAreIndependent(): void
    {
        $index = new GroupIndex();
        $index->add('a', 'student');
        $index->add('b', 'teacher');

        self::assertFalse($index->hasConflict('a'));
        self::assertSame(['student'], $index->roles('a'));
        self::assertSame(['teacher'], $index->roles('b'));
    }

    public function testConsumeCountsDownAndForgetsThePairAtTheEnd(): void
    {
        $index = new GroupIndex();
        $index->add('k', 'student');
        $index->add('k', 'student');
        $index->add('k', 'student');

        $index->consume('k');
        self::assertSame(2, $index->remaining('k'));
        self::assertSame(['student'], $index->roles('k'));

        $index->consume('k');
        $index->consume('k');
        self::assertSame(0, $index->remaining('k'));
        self::assertSame([], $index->roles('k'));
    }

    public function testAnUnknownPairIsEmpty(): void
    {
        $index = new GroupIndex();

        self::assertFalse($index->hasConflict('nope'));
        self::assertSame(0, $index->remaining('nope'));
    }
}
