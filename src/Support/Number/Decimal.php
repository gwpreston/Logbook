<?php

declare(strict_types=1);

namespace Logbook\Support\Number;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\DivisionByZeroException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use OverflowException;

/**
 * Exact arithmetic helpers for canonical decimal strings ("-1234.5").
 *
 * Money and stored quantities never pass through floats on their way to the
 * database: they are carried as canonical strings, or as integers scaled by a
 * power of ten, and rounded half away from zero.
 */
final class Decimal
{
    private const string CANONICAL = '/^-?\d+(?:\.\d+)?$/';

    /**
     * The most significant digits an operand may have on the brick/math
     * route. Far past any real reading or price (a mistyped odometer times a
     * month's seconds is about 25), and short enough that brick/math stays
     * fast without gmp or bcmath: a 30,000-digit number from an API field or
     * a CSV cell took seconds of CPU (security review of Phase 54.14).
     */
    private const int MAX_DIGITS = 40;

    public static function isCanonical(string $value): bool
    {
        return preg_match(self::CANONICAL, $value) === 1;
    }

    /**
     * "12.3456" at scale 2 → 1235 (half away from zero).
     *
     * @throws InvalidArgumentException when $value is not canonical
     * @throws OverflowException when the result does not fit in a PHP int
     */
    public static function toScaledInt(string $value, int $scale): int
    {
        if (!self::isCanonical($value)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a canonical decimal.', $value));
        }

        $negative = str_starts_with($value, '-');

        // Most calls need no rounding: the value has no more places than
        // asked for, and its digits fit. Then it is its digits times a power
        // of ten, worked out without splitting the string (Phase 54.5: a busy
        // page makes hundreds of thousands of these calls).
        $unsigned = $negative ? substr($value, 1) : $value;
        $dot = strpos($unsigned, '.');
        $shift = $dot === false ? $scale : $scale - (strlen($unsigned) - $dot - 1);
        if ($shift >= 0) {
            $raw = $dot === false ? $unsigned : substr($unsigned, 0, $dot) . substr($unsigned, $dot + 1);
            if (strlen($raw) + $shift <= 18) {
                $magnitude = (int) $raw * 10 ** $shift;

                return $negative ? -$magnitude : $magnitude;
            }
        }

        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $whole = ltrim($whole, '0');

        $kept = str_pad(substr($fraction, 0, $scale), $scale, '0');
        $roundUp = strlen($fraction) > $scale && (int) $fraction[$scale] >= 5;

        $digits = ltrim($whole . $kept, '0');
        if (strlen($digits) > 18) {
            throw new OverflowException(sprintf('"%s" is too large.', $value));
        }

        $magnitude = (int) ($digits === '' ? '0' : $digits) + ($roundUp ? 1 : 0);

        return $negative ? -$magnitude : $magnitude;
    }

    /**
     * 1235 at scale 2 → "12.35".
     */
    public static function fromScaledInt(int $value, int $scale): string
    {
        $digits = str_pad((string) abs($value), $scale + 1, '0', STR_PAD_LEFT);
        $sign = $value < 0 ? '-' : '';

        if ($scale === 0) {
            return $sign . $digits;
        }

        return $sign . substr($digits, 0, -$scale) . '.' . substr($digits, -$scale);
    }

    /**
     * Round a canonical decimal to exactly $scale places: "1.2345" → "1.235".
     */
    public static function round(string $value, int $scale): string
    {
        return self::fromScaledInt(self::toScaledInt($value, $scale), $scale);
    }

    /**
     * Canonical string for a float. Only for values that already went
     * through floats (unit conversions, SQLite REAL columns).
     */
    public static function fromFloat(float $value, int $scale): string
    {
        $formatted = number_format($value, $scale, '.', '');

        return $formatted === '-' . number_format(0, $scale, '.', '') ? substr($formatted, 1) : $formatted;
    }

    public static function compare(string $a, string $b): int
    {
        $scale = max(self::scaleOf($a), self::scaleOf($b));

        return self::toScaledInt($a, $scale) <=> self::toScaledInt($b, $scale);
    }

    public static function add(string $a, string $b): string
    {
        $scale = max(self::scaleOf($a), self::scaleOf($b));

        return self::fromScaledInt(self::toScaledInt($a, $scale) + self::toScaledInt($b, $scale), $scale);
    }

    public static function subtract(string $a, string $b): string
    {
        $scale = max(self::scaleOf($a), self::scaleOf($b));

        return self::fromScaledInt(self::toScaledInt($a, $scale) - self::toScaledInt($b, $scale), $scale);
    }

    /**
     * $a × $b rounded to $scale places (half away from zero), exactly.
     *
     * Only if an operand or the intermediate product would not fit in a PHP
     * int (far beyond any real fuel quantity or price) does it fall back to
     * brick/math, which is slower but just as exact. An operand of more than
     * 18 digits goes there before toScaledInt() can throw (K187: a mistyped
     * odometer's distance times a month's seconds).
     *
     * @throws OverflowException when an operand has more than MAX_DIGITS digits
     */
    public static function multiply(string $a, string $b, int $scale): string
    {
        if (self::tooLongForInt($a) || self::tooLongForInt($b)) {
            return self::bigProduct($a, $b, $scale);
        }

        $scaleA = self::scaleOf($a);
        $scaleB = self::scaleOf($b);
        $intA = self::toScaledInt($a, $scaleA);
        $intB = self::toScaledInt($b, $scaleB);

        if ($intB !== 0 && abs($intA) > intdiv(PHP_INT_MAX, abs($intB))) {
            return self::bigProduct($a, $b, $scale);
        }

        return self::rescale($intA * $intB, $scaleA + $scaleB, $scale) ?? self::bigProduct($a, $b, $scale);
    }

    /**
     * $a ÷ $b rounded to $scale places (half away from zero), exactly (with
     * the same brick/math fallback as multiply(), also taken first for an
     * operand of more than 18 digits, K187).
     *
     * @throws InvalidArgumentException when $b is zero
     * @throws OverflowException when an operand has more than MAX_DIGITS digits
     */
    public static function divide(string $a, string $b, int $scale): string
    {
        if (self::tooLongForInt($a) || self::tooLongForInt($b)) {
            return self::bigQuotient($a, $b, $scale);
        }

        $scaleA = self::scaleOf($a);
        $scaleB = self::scaleOf($b);
        $numerator = self::toScaledInt($a, $scaleA);
        $denominator = self::toScaledInt($b, $scaleB);
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        // a/b = (A / 10^sa) / (B / 10^sb); the result scaled by 10^scale is
        // A × 10^(scale + sb - sa) / B.
        $shift = $scale + $scaleB - $scaleA;
        $numerator = $shift >= 0 ? self::timesPowerOfTen($numerator, $shift) : $numerator;
        $denominator = $shift < 0 ? self::timesPowerOfTen($denominator, -$shift) : $denominator;
        if ($numerator === null || $denominator === null) {
            return self::bigQuotient($a, $b, $scale);
        }

        return self::fromScaledInt(self::roundedDivision($numerator, $denominator), $scale);
    }

    /**
     * Whether a canonical value has more digits than multiply() and divide()
     * accept (MAX_DIGITS), so input can be refused with a validation error
     * before it reaches them: the API answers 422, a CSV import marks the
     * row (#614). A non-canonical value answers false; parsing rejects it.
     */
    public static function tooLong(string $value): bool
    {
        return strlen($value) > self::MAX_DIGITS
            && self::isCanonical($value)
            && self::significantDigits($value) > self::MAX_DIGITS;
    }

    /**
     * Drop insignificant zeros: "12.500" → "12.5", "3.000" → "3".
     */
    public static function trim(string $value): string
    {
        if (!str_contains($value, '.')) {
            return $value;
        }

        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '-0' ? '0' : $trimmed;
    }

    /**
     * $a × $b at $scale for products whose scaled integers would overflow.
     * HalfUp rounds a tie away from zero, as roundedDivision() does.
     */
    private static function bigProduct(string $a, string $b, int $scale): string
    {
        return BigDecimal::of($a)->multipliedBy($b)->toScale(self::places($scale), RoundingMode::HalfUp)->toString();
    }

    /**
     * $a ÷ $b at $scale for quotients whose scaled integers would overflow.
     * HalfUp rounds a tie away from zero, as roundedDivision() does.
     */
    private static function bigQuotient(string $a, string $b, int $scale): string
    {
        try {
            return BigDecimal::of($a)->dividedBy($b, self::places($scale), RoundingMode::HalfUp)->toString();
        } catch (DivisionByZeroException) {
            // A long $a over a short zero $b lands here: the same exception
            // as the int path, as divide()'s docblock promises.
            throw new InvalidArgumentException('Division by zero.');
        }
    }

    /**
     * Whether a canonical decimal has more significant digits (whole and
     * fraction together) than toScaledInt() can hold at its own scale.
     * A non-canonical value answers false, so toScaledInt() still rejects it.
     *
     * @throws OverflowException past MAX_DIGITS, as toScaledInt() did for
     *   anything past 18 before brick/math took the long operands
     */
    private static function tooLongForInt(string $value): bool
    {
        // The length test first: almost every call is short and stops there.
        if (strlen($value) <= 18 || !self::isCanonical($value)) {
            return false;
        }
        $digits = self::significantDigits($value);
        if ($digits > self::MAX_DIGITS) {
            throw new OverflowException(sprintf('A number of %d digits is too large.', $digits));
        }

        return $digits > 18;
    }

    /**
     * Digits in a canonical value, whole and fraction, without leading zeros.
     */
    private static function significantDigits(string $value): int
    {
        return strlen(ltrim(str_replace(['-', '.'], '', $value), '0'));
    }

    /**
     * @return int<0, max>
     */
    private static function places(int $scale): int
    {
        return $scale >= 0 ? $scale : throw new InvalidArgumentException('A scale is never negative.');
    }

    private static function scaleOf(string $value): int
    {
        $dot = strpos($value, '.');

        return $dot === false ? 0 : strlen($value) - $dot - 1;
    }

    /**
     * An integer at scale $from re-expressed at scale $to (rounded), or null
     * on overflow.
     */
    private static function rescale(int $value, int $from, int $to): ?string
    {
        if ($to >= $from) {
            $scaled = self::timesPowerOfTen($value, $to - $from);

            return $scaled === null ? null : self::fromScaledInt($scaled, $to);
        }

        // 10^19 and up is beyond a PHP int: a zero stays zero, anything else
        // takes the caller's brick/math fallback (multiply() of two long scales).
        if ($from - $to > 18) {
            return $value === 0 ? self::fromScaledInt(0, $to) : null;
        }

        return self::fromScaledInt(self::roundedDivision($value, 10 ** ($from - $to)), $to);
    }

    private static function timesPowerOfTen(int $value, int $exponent): ?int
    {
        if ($exponent > 18) {
            return $value === 0 ? 0 : null;
        }
        // The exponent is 0..18 here, so 10^exponent always fits in an int;
        // the cast only tells static analysis that `**` didn't give a float.
        $factor = (int) (10 ** $exponent);

        return abs($value) > intdiv(PHP_INT_MAX, $factor) ? null : $value * $factor;
    }

    /**
     * $numerator / $denominator rounded half away from zero.
     */
    private static function roundedDivision(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = abs($numerator % $denominator);

        // 2r >= |d|, written so it cannot overflow.
        if ($remainder >= abs($denominator) - $remainder) {
            $quotient += ($numerator < 0) === ($denominator < 0) ? 1 : -1;
        }

        return $quotient;
    }
}
