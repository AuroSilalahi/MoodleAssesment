<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Turns the institution's local time (Pacific/Auckland, no offset) into UTC. */
final class DateParser
{
    public const INSTITUTION_TIMEZONE = 'Pacific/Auckland';

    // YYYY-MM-DDTHH:MM, optional :SS, optional fraction. Anything with Z or an offset does not match.
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?$/D';

    private \DateTimeZone $local;
    private \DateTimeZone $utc;

    public function __construct()
    {
        $this->local = new \DateTimeZone(self::INSTITUTION_TIMEZONE);
        $this->utc = new \DateTimeZone('UTC');
    }

    /** @throws \InvalidArgumentException with a message that says what is wrong */
    public function toUtc(string $value): \DateTimeImmutable
    {
        $value = trim($value);

        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new \InvalidArgumentException(
                "'$value' is not in the format YYYY-MM-DDTHH:MM:SS (local time, no offset)"
            );
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = (int) ($m[6] ?? 0);

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new \InvalidArgumentException("'$value' is not a real date and time");
        }

        $wallClock = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        $moment = new \DateTimeImmutable($wallClock, $this->local);

        // When the clocks go forward, PHP quietly moves a time that never existed to an hour later.
        // If the clock reading changed, the time was in the gap.
        if ($moment->format('Y-m-d H:i:s') !== $wallClock) {
            throw new \InvalidArgumentException(
                "'$value' does not exist in " . self::INSTITUTION_TIMEZONE . ' (the clocks skip this hour)'
            );
        }

        // When the clocks go back, the same clock reading happens twice and PHP picks the LATER one.
        // We decided to use the FIRST one. If one hour earlier shows the same clock reading, use that.
        $earlier = $moment->setTimestamp($moment->getTimestamp() - 3600);
        if ($earlier->format('Y-m-d H:i:s') === $wallClock) {
            $moment = $earlier;
        }

        return $moment->setTimezone($this->utc);
    }
}
