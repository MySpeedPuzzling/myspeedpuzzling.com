<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * How an organiser's list of points is read, where the file alone does not tell. null = nobody said.
 */
final readonly class RankingReading
{
    // "1,234" in this list
    public const string THOUSANDS = 'thousands';
    public const string DECIMALS = 'decimals';

    /**
     * @param null|bool $dayFirst 03/07 = the 3rd of July
     * @param null|self::THOUSANDS|self::DECIMALS $separator what one separator with three digits behind it means
     * @param bool $surnameFirst "Vale Robin" = Robin Vale
     */
    public function __construct(
        public null|bool $dayFirst = null,
        public null|string $separator = null,
        public bool $surnameFirst = false,
    ) {
    }

    /**
     * @return null|self::THOUSANDS|self::DECIMALS
     */
    public static function separator(mixed $value): null|string
    {
        return $value === self::THOUSANDS || $value === self::DECIMALS ? $value : null;
    }
}
