<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A big number shown as a floor with a "+" ("12,800+" for 12,884): three significant digits, never more than the
 * real number - like the store listings' numbers (tools/store-metadata/numbers.json). Below 1,000 the number stays
 * as it is.
 */
final class RoundedDownCount
{
    public static function of(int $count): int
    {
        if ($count < 1000) {
            return max(0, $count);
        }

        $step = 10 ** (strlen((string) $count) - 3);

        return intdiv($count, $step) * $step;
    }
}
