<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Tests\DatabaseTestCase;

final class EnrolmentRepositoryTest extends DatabaseTestCase
{
    public function testTableExistsOnlyAfterTheSchemaIsCreated(): void
    {
        self::assertFalse((new EnrolmentRepository($this->pdo))->tableExists());

        $this->createTable();

        self::assertTrue((new EnrolmentRepository($this->pdo))->tableExists());
    }

    public function testNoPairsAndNoTableGiveAnEmptyResultWithoutError(): void
    {
        $repository = new EnrolmentRepository($this->pdo);

        self::assertSame([], $repository->findByPairs([['a@example.com', 'CS101']]));

        $this->createTable();

        self::assertSame([], (new EnrolmentRepository($this->pdo))->findByPairs([]));
    }

    public function testFindsOnlyTheRequestedPairs(): void
    {
        $this->createTable();
        $this->store(['email' => 'a@example.com', 'course_code' => 'CS101']);
        $this->store(['email' => 'a@example.com', 'course_code' => 'CS102']);
        $this->store(['email' => 'b@example.com', 'course_code' => 'CS101']);

        $found = (new EnrolmentRepository($this->pdo))->findByPairs([['a@example.com', 'CS101'], ['b@example.com', 'CS101']]);

        self::assertCount(2, $found);
        self::assertSame(['a@example.com|CS101', 'b@example.com|CS101'], array_map(fn ($e) => "$e->email|$e->courseCode", $found));
    }

    public function testEmailAndCourseMustMatchTogether(): void
    {
        $this->createTable();
        $this->store(['email' => 'a@example.com', 'course_code' => 'CS102']);
        $this->store(['email' => 'b@example.com', 'course_code' => 'CS101']);

        $found = (new EnrolmentRepository($this->pdo))->findByPairs([
            ['a@example.com', 'CS101'],
            ['b@example.com', 'CS102'],
        ]);

        self::assertSame([], $found);
    }

    public function testValuesComeBackAsUtcSecondsAndDecodedExtra(): void
    {
        $this->createTable();
        $this->store(['notes' => 'Hello', 'extra' => '{"campus": "B"}']);

        [$stored] = (new EnrolmentRepository($this->pdo))->findByPairs([['a@example.com', 'CS101']]);

        self::assertSame((new \DateTimeImmutable('2026-03-10 20:00:00 UTC'))->getTimestamp(), $stored->startsAt);
        self::assertSame((new \DateTimeImmutable('2026-11-11 04:00:00 UTC'))->getTimestamp(), $stored->endsAt);
        self::assertSame((new \DateTimeImmutable('2026-02-09 19:00:00 UTC'))->getTimestamp(), $stored->sourceUpdatedAt);
        self::assertSame('Hello', $stored->notes);
        self::assertSame(['campus' => 'B'], $stored->extra);
        self::assertSame('student', $stored->role);
    }

    public function testSpecialCharactersInValuesAreSafe(): void
    {
        $this->createTable();
        $this->store(['email' => "o'brien@example.com", 'course_code' => 'CS"1;--']);

        $found = (new EnrolmentRepository($this->pdo))->findByPairs([["o'brien@example.com", 'CS"1;--']]);

        self::assertCount(1, $found);
        self::assertSame(1, $this->countRows());
    }
}
