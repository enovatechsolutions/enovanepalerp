<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Deterministic Bikram Sambat (BS) <-> Gregorian (AD) converter and
 * Nepal fiscal period helper (Fiscal Year runs Shrawan 1 to Ashadh end).
 */
final class BikramSambatCalendar
{
    private const ANCHOR_BS_YEAR = 2080;

    private const ANCHOR_AD_DATE = '2023-04-14'; // 2080-01-01 BS

    /**
     * Days in each BS month [Baishakh (1) .. Chaitra (12)].
     *
     * @var array<int, array<int, int>>
     */
    private const BS_MONTH_DAYS = [
        2075 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2076 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
        2077 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
        2078 => [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
        2079 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2080 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
        2081 => [31, 31, 32, 32, 31, 30, 30, 30, 29, 30, 30, 30],
        2082 => [30, 32, 31, 32, 31, 30, 30, 30, 29, 30, 30, 30],
        2083 => [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30],
        2084 => [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30],
        2085 => [31, 32, 31, 32, 30, 31, 30, 30, 29, 30, 30, 30],
        2086 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2087 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
        2088 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
        2089 => [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
        2090 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
    ];

    private const MONTH_NAMES = [
        1 => 'Baishakh',
        2 => 'Jestha',
        3 => 'Ashadh',
        4 => 'Shrawan',
        5 => 'Bhadra',
        6 => 'Ashwin',
        7 => 'Kartik',
        8 => 'Mangsir',
        9 => 'Poush',
        10 => 'Magh',
        11 => 'Falgun',
        12 => 'Chaitra',
    ];

    public static function monthName(int $month): string
    {
        return self::MONTH_NAMES[$month]
            ?? throw new InvalidArgumentException("Invalid BS month: {$month}");
    }

    public static function daysInMonth(int $year, int $month): int
    {
        if (! isset(self::BS_MONTH_DAYS[$year]) || $month < 1 || $month > 12) {
            throw new InvalidArgumentException("Unsupported BS year/month: {$year}-{$month}");
        }

        return self::BS_MONTH_DAYS[$year][$month - 1];
    }

    /**
     * @return array{year: int, month: int, day: int, formatted: string, vat_period: string, month_name: string}
     */
    public static function adToBs(string $adDate): array
    {
        $target = CarbonImmutable::parse($adDate)->startOfDay();
        $anchor = CarbonImmutable::parse(self::ANCHOR_AD_DATE)->startOfDay();
        $diffDays = (int) $anchor->diffInDays($target, false);

        $year = self::ANCHOR_BS_YEAR;
        $month = 1;
        $day = 1;

        if ($diffDays >= 0) {
            $remaining = $diffDays;
            while ($remaining > 0) {
                $daysInCurrentYear = self::daysInYear($year);
                if ($remaining >= $daysInCurrentYear && isset(self::BS_MONTH_DAYS[$year + 1])) {
                    $remaining -= $daysInCurrentYear;
                    $year++;

                    continue;
                }

                $daysInCurrentMonth = self::daysInMonth($year, $month);
                if ($remaining >= $daysInCurrentMonth) {
                    $remaining -= $daysInCurrentMonth;
                    $month++;
                    if ($month > 12) {
                        $month = 1;
                        $year++;
                    }
                } else {
                    $day += $remaining;
                    $remaining = 0;
                }
            }
        } else {
            $remaining = abs($diffDays);
            while ($remaining > 0) {
                if ($day > 1) {
                    $step = min($remaining, $day - 1);
                    $day -= $step;
                    $remaining -= $step;

                    continue;
                }

                $month--;
                if ($month < 1) {
                    $year--;
                    $month = 12;
                }
                $daysInPrevMonth = self::daysInMonth($year, $month);
                if ($remaining >= $daysInPrevMonth) {
                    $remaining -= $daysInPrevMonth;
                    $day = 1;
                } else {
                    $day = $daysInPrevMonth - $remaining + 1;
                    $remaining = 0;
                }
            }
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'formatted' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            'vat_period' => sprintf('%04d-%02d', $year, $month),
            'month_name' => self::monthName($month),
        ];
    }

    public static function bsToAd(int $year, int $month, int $day): string
    {
        $maxDay = self::daysInMonth($year, $month);
        if ($day < 1 || $day > $maxDay) {
            throw new InvalidArgumentException("Invalid BS day {$day} for {$year}-{$month}");
        }

        $offsetDays = 0;
        if ($year >= self::ANCHOR_BS_YEAR) {
            for ($y = self::ANCHOR_BS_YEAR; $y < $year; $y++) {
                $offsetDays += self::daysInYear($y);
            }
            for ($m = 1; $m < $month; $m++) {
                $offsetDays += self::daysInMonth($year, $m);
            }
            $offsetDays += ($day - 1);
        } else {
            for ($y = self::ANCHOR_BS_YEAR - 1; $y > $year; $y--) {
                $offsetDays -= self::daysInYear($y);
            }
            for ($m = 12; $m > $month; $m--) {
                $offsetDays -= self::daysInMonth($year, $m);
            }
            $offsetDays -= (self::daysInMonth($year, $month) - $day + 1);
        }

        return CarbonImmutable::parse(self::ANCHOR_AD_DATE)
            ->addDays($offsetDays)
            ->toDateString();
    }

    /**
     * Generate the 12 monthly BS periods (Shrawan .. Ashadh) for a Nepal Fiscal Year
     * identified by its starting BS year (e.g. 2083 => FY 2083/84).
     *
     * @return array<int, array{sequence: int, bs_year: int, bs_month: int, month_name: string, period_code: string, start_date: string, end_date: string, vat_due_date: string}>
     */
    public static function generateFiscalYearPeriods(int $startBsYear): array
    {
        $sequenceOrder = [
            [$startBsYear, 4],
            [$startBsYear, 5],
            [$startBsYear, 6],
            [$startBsYear, 7],
            [$startBsYear, 8],
            [$startBsYear, 9],
            [$startBsYear, 10],
            [$startBsYear, 11],
            [$startBsYear, 12],
            [$startBsYear + 1, 1],
            [$startBsYear + 1, 2],
            [$startBsYear + 1, 3],
        ];

        $periods = [];
        foreach ($sequenceOrder as $index => [$bsYear, $bsMonth]) {
            $lastDay = self::daysInMonth($bsYear, $bsMonth);
            $nextYear = $bsMonth === 12 ? $bsYear + 1 : $bsYear;
            $nextMonth = $bsMonth === 12 ? 1 : $bsMonth + 1;
            $dueDay = min(25, self::daysInMonth($nextYear, $nextMonth));

            $periods[] = [
                'sequence' => $index + 1,
                'bs_year' => $bsYear,
                'bs_month' => $bsMonth,
                'month_name' => self::monthName($bsMonth),
                'period_code' => sprintf('%04d-%02d', $bsYear, $bsMonth),
                'start_date' => self::bsToAd($bsYear, $bsMonth, 1),
                'end_date' => self::bsToAd($bsYear, $bsMonth, $lastDay),
                'vat_due_date' => self::bsToAd($nextYear, $nextMonth, $dueDay),
            ];
        }

        return $periods;
    }

    public static function fiscalYearCodeFromBs(int $bsYear, int $bsMonth): string
    {
        $startYear = self::fiscalStartYearFromBs($bsYear, $bsMonth);
        $endSuffix = ($startYear + 1) % 100;

        return sprintf('%04d/%02d', $startYear, $endSuffix);
    }

    /**
     * BS year in which the fiscal year containing the given month starts (Shrawan is month 4).
     */
    public static function fiscalStartYearFromBs(int $bsYear, int $bsMonth): int
    {
        return $bsMonth >= 4 ? $bsYear : $bsYear - 1;
    }

    private static function daysInYear(int $year): int
    {
        if (! isset(self::BS_MONTH_DAYS[$year])) {
            throw new InvalidArgumentException("Unsupported BS year: {$year}");
        }

        return array_sum(self::BS_MONTH_DAYS[$year]);
    }
}
