<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\DateParser;
use PHPUnit\Framework\TestCase;

final class DateParserTest extends TestCase
{
    private function utc(string $local): string
    {
        return (new DateParser())->toUtc($local)->format('Y-m-d H:i:s');
    }

    public function testSummerTimeIsThirteenHoursAheadOfUtc(): void
    {
        self::assertSame('2026-03-10 20:00:00', $this->utc('2026-03-11T09:00:00'));
    }

    public function testWinterTimeIsTwelveHoursAheadOfUtc(): void
    {
        self::assertSame('2026-06-30 21:00:00', $this->utc('2026-07-01T09:00:00'));
    }

    public function testResultIsInUtc(): void
    {
        self::assertSame('UTC', (new DateParser())->toUtc('2026-03-11T09:00:00')->getTimezone()->getName());
    }

    public function testSecondsAndFractionsAreOptional(): void
    {
        self::assertSame('2026-03-10 20:00:00', $this->utc('2026-03-11T09:00'));
        self::assertSame('2026-03-10 20:00:00', $this->utc('2026-03-11T09:00:00.500'));
    }

    public function testClocksGoForwardOnTheLastSundayOfSeptember(): void
    {
        self::assertSame('2026-09-26 13:59:59', $this->utc('2026-09-27T01:59:59')); // still UTC+12
        self::assertSame('2026-09-26 14:00:00', $this->utc('2026-09-27T03:00:00')); // now UTC+13
    }

    public function testATimeThatNeverExistedIsRejected(): void
    {
        foreach (['2026-09-27T02:00:00', '2026-09-27T02:30:00', '2026-09-27T02:59:59'] as $value) {
            try {
                (new DateParser())->toUtc($value);
                self::fail("$value should not exist");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('does not exist', $e->getMessage());
            }
        }
    }

    public function testClocksGoBackOnTheFirstSundayOfApril(): void
    {
        self::assertSame('2026-04-04 12:59:59', $this->utc('2026-04-05T01:59:59')); // UTC+13
        self::assertSame('2026-04-04 15:00:00', $this->utc('2026-04-05T03:00:00')); // UTC+12
    }

    public function testATimeThatHappensTwiceUsesTheFirstOccurrence(): void
    {
        self::assertSame('2026-04-04 13:00:00', $this->utc('2026-04-05T02:00:00')); // UTC+13, not +12
        self::assertSame('2026-04-04 13:30:00', $this->utc('2026-04-05T02:30:00'));
        self::assertSame('2026-04-04 13:59:59', $this->utc('2026-04-05T02:59:59'));
    }

    public function testBadValuesAreRejected(): void
    {
        $bad = [
            '', 'not a date', '11/03/2026', '2026-03-11 09:00:00', '2026-03-11T09:00:00Z',
            '2026-03-11T09:00:00+13:00', '2026-02-30T09:00:00', '2026-13-01T00:00:00',
            '2026-03-11T24:00:00', '2026-03-11T09:60:00', '2026-03-11T09:00:60', '0000-01-01T00:00:00',
        ];
        foreach ($bad as $value) {
            try {
                (new DateParser())->toUtc($value);
                self::fail("'$value' should be rejected");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
