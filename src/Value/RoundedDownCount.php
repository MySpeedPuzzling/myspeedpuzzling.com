<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A big number shown as a round floor with a "+" ("12 500+" for 12,888, "49 000+" for 49,364): down to the nearest STEP,
 * never more than the real number. Its thousands stand apart by a no-break space in every language, already from 1,000 up
 * (Jan, 2026-12-26: a space instead of the comma). An exact number, also one beside it, is PlainNumber's ("49364").
 * Below 1,000 the number stays as it is (a floor of 500 would say "0+").
 */
final class RoundedDownCount
{
    public const int STEP = 500;

    private const string NO_BREAK_SPACE = "\u{00A0}";

    public static function of(int $count): int
    {
        if ($count < 1000) {
            return max(0, $count);
        }

        return intdiv($count, self::STEP) * self::STEP;
    }

    public static function format(int $count): string
    {
        return number_format(self::of($count), 0, '', self::NO_BREAK_SPACE);
    }
}
