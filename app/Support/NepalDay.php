<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Days as the people of Nepal count them. The server clock runs in UTC and changes the day at 05:45.
 */
final class NepalDay
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now('Asia/Kathmandu')->toDateString(), 'UTC');
    }

    /**
     * Negative for a day in the past.
     */
    public static function daysUntil(CarbonImmutable $day): int
    {
        return (int) self::today()->diffInDays(CarbonImmutable::parse($day->toDateString(), 'UTC'), absolute: false);
    }
}
