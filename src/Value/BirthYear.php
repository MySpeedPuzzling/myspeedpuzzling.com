<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The one rule for what `player.birth_year` may hold (docs/features/player-birth-year.md): a year from OLDEST up to
 * the year of a player who is MINIMUM_AGE this year. Younger years are never offered nor stored - knowing that a player
 * is a child would bring the duties of COPPA (verifiable parental consent under 13), Art. 8 GDPR and Google Play's
 * Families policy, while the Terms let nobody under 13 have an account. The newest year moves on by itself every
 * New Year.
 */
final class BirthYear
{
    public const int OLDEST = 1920;

    public const int MINIMUM_AGE = 13;

    public static function newest(DateTimeImmutable $now): int
    {
        return (int) $now->format('Y') - self::MINIMUM_AGE;
    }

    public static function isAllowed(int $year, DateTimeImmutable $now): bool
    {
        return $year >= self::OLDEST && $year <= self::newest($now);
    }

    /**
     * Newest first - the years most players pick are near the top of the list
     *
     * @return list<int>
     */
    public static function choices(DateTimeImmutable $now): array
    {
        return range(self::newest($now), self::OLDEST);
    }
}
