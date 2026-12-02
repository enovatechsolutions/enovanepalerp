<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact decimal monetary helper backed by BCMath (never float arithmetic).
 *
 * Intermediate calculations use 4 decimal places; authoritative ledger
 * and document totals are rounded half-up to 2 decimal places.
 */
final class Money
{
    public const INTERNAL_SCALE = 4;

    public const DISPLAY_SCALE = 2;

    public static function normalize(string|int|float $value, int $scale = self::INTERNAL_SCALE): string
    {
        if (is_float($value)) {
            $raw = sprintf('%.8F', $value);
            $raw = str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
            if ($raw === '' || $raw === '-') {
                $raw = '0';
            }
        } else {
            $raw = trim((string) $value);
        }

        if ($raw === '' || ! preg_match('/^-?\d+(?:\.\d+)?$/', $raw)) {
            throw new InvalidArgumentException("Invalid numeric monetary value: {$value}");
        }

        return bcadd($raw, '0', $scale);
    }

    public static function add(string|int|float $a, string|int|float $b, int $scale = self::INTERNAL_SCALE): string
    {
        return bcadd(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function sub(string|int|float $a, string|int|float $b, int $scale = self::INTERNAL_SCALE): string
    {
        return bcsub(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function mul(string|int|float $a, string|int|float $b, int $scale = self::INTERNAL_SCALE): string
    {
        return bcmul(self::normalize($a, 8), self::normalize($b, 8), $scale);
    }

    public static function div(string|int|float $a, string|int|float $b, int $scale = self::INTERNAL_SCALE): string
    {
        $divisor = self::normalize($b, 8);
        if (bccomp($divisor, '0', 8) === 0) {
            throw new InvalidArgumentException('Division by zero in Money::div');
        }

        return bcdiv(self::normalize($a, 8), $divisor, $scale);
    }

    /**
     * Half-up rounding to the requested decimal places using pure string math.
     */
    public static function round(string|int|float $value, int $precision = self::DISPLAY_SCALE): string
    {
        $normalized = self::normalize($value, $precision + 4);
        $negative = str_starts_with($normalized, '-');
        $abs = $negative ? substr($normalized, 1) : $normalized;

        $factor = '0.'.str_repeat('0', $precision).'5';
        $adjusted = bcadd($abs, $factor, $precision + 4);

        [$whole, $frac] = array_pad(explode('.', $adjusted, 2), 2, '');
        $frac = str_pad(substr($frac, 0, $precision), $precision, '0');
        $result = $precision > 0 ? "{$whole}.{$frac}" : $whole;

        if ($negative && bccomp($result, '0', $precision) !== 0) {
            return '-'.$result;
        }

        return $result;
    }

    public static function percent(string|int|float $base, string|int|float $ratePercent, int $precision = self::DISPLAY_SCALE): string
    {
        $raw = self::div(self::mul($base, $ratePercent, 6), '100', 6);

        return self::round($raw, $precision);
    }

    public static function toBaseNpr(string|int|float $foreignAmount, string|int|float $exchangeRate, int $precision = self::DISPLAY_SCALE): string
    {
        $raw = self::mul($foreignAmount, $exchangeRate, 6);

        return self::round($raw, $precision);
    }

    public static function sum(iterable $values, int $scale = self::DISPLAY_SCALE): string
    {
        $total = self::normalize('0', $scale);
        foreach ($values as $value) {
            $total = self::add($total, $value, $scale);
        }

        return $total;
    }

    public static function cmp(string|int|float $a, string|int|float $b, int $scale = self::INTERNAL_SCALE): int
    {
        return bccomp(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function eq(string|int|float $a, string|int|float $b, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::cmp($a, $b, $scale) === 0;
    }

    public static function gt(string|int|float $a, string|int|float $b, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::cmp($a, $b, $scale) > 0;
    }

    public static function gte(string|int|float $a, string|int|float $b, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::cmp($a, $b, $scale) >= 0;
    }

    public static function lt(string|int|float $a, string|int|float $b, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::cmp($a, $b, $scale) < 0;
    }

    public static function lte(string|int|float $a, string|int|float $b, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::cmp($a, $b, $scale) <= 0;
    }

    public static function isZero(string|int|float $a, int $scale = self::DISPLAY_SCALE): bool
    {
        return self::eq($a, '0', $scale);
    }
}
