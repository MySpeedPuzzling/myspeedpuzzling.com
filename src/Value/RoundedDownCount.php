<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use NumberFormatter;

/**
 * A big number shown as a round floor with a "+" ("12,500+" for 12,888, "49,000+" for 49,364): down to the nearest
 * STEP, never more than the real number, written with the locale's thousands separator (en 12,500 · cs/fr 12 500 ·
 * de/es 12.500) - like the store listings' floors (tools/store-metadata/numbers.json). Below 1,000 the number stays as
 * it is (a floor of 500 would say "0+").
 */
final class RoundedDownCount
{
    public const int STEP = 500;

    public static function of(int $count): int
    {
        if ($count < 1000) {
            return max(0, $count);
        }

        return intdiv($count, self::STEP) * self::STEP;
    }

    public static function format(int $count, null|string $locale = null): string
    {
        $floor = self::of($count);
        $formatted = new NumberFormatter($locale ?? \Locale::getDefault(), NumberFormatter::DECIMAL)->format($floor);

        return is_string($formatted) ? $formatted : (string) $floor;
    }
}
