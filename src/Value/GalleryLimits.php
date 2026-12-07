<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The caps of player galleries (docs/features/galleries.md §2.4, §8). Free players make up to FREE albums, members as
 * many as they like - from the day galleries switch on, with no flag of its own (Jan, Q 7). The photo wall never
 * counts. A lapsed member keeps every gallery; only creating one more is refused while the count is at or above FREE
 * (the ComparisonLimits rule).
 */
final class GalleryLimits
{
    public const int FREE = 3;
    public const int MAX_ITEMS = 500;
    public const int TITLE_MAX = 80;
    public const int DESCRIPTION_MAX = 500;

    /**
     * How many albums the player may have - null = no cap
     */
    public static function forMembership(bool $member): null|int
    {
        return $member ? null : self::FREE;
    }
}
