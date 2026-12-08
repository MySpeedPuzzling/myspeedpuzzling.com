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

    /**
     * An album's title as stored: trimmed, 1..TITLE_MAX characters (the form says so first)
     */
    public static function title(string $title): string
    {
        $title = trim($title);

        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new \InvalidArgumentException(sprintf('A gallery title has 1 to %d characters.', self::TITLE_MAX));
        }

        return $title;
    }

    /**
     * An album's description as stored: trimmed, null when empty, at most DESCRIPTION_MAX characters
     */
    public static function description(null|string $description): null|string
    {
        $description = trim((string) $description);

        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new \InvalidArgumentException(sprintf('A gallery description has at most %d characters.', self::DESCRIPTION_MAX));
        }

        return $description === '' ? null : $description;
    }
}
