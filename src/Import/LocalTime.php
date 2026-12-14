<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeZone;

/** Converts the institution's offset-less local timestamps to UTC, strictly. */
final class LocalTime
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?$/i';

    private readonly DateTimeZone $zone;

    public function __construct(string $zone = 'Pacific/Auckland')
    {
        $this->zone = new DateTimeZone($zone);
    }

    /**
     * Returns a Unix timestamp, or null when the value is not a real local time.
     * A time skipped by daylight saving is invalid. A time that occurs twice resolves
     * to the first occurrence. Fractions of a second are dropped.
     */
    public function toUtc(string $value): ?int
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute] = array_map('intval', array_slice($m, 0, 6));
        $second = (int) ($m[6] ?? 0);
        if ($year < 1900 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $wall = gmmktime($hour, $minute, $second, $month, $day, $year);
        $candidates = [];
        // The offsets in force a day either side cover both sides of any transition.
        foreach ([$wall - 86400, $wall + 86400] as $probe) {
            $offset = $this->offsetAt($probe);
            if ($this->offsetAt($wall - $offset) === $offset) {
                $candidates[] = $wall - $offset;
            }
        }

        return $candidates === [] ? null : min($candidates);
    }

    private function offsetAt(int $timestamp): int
    {
        return $this->zone->getOffset(new \DateTimeImmutable('@' . $timestamp));
    }
}
