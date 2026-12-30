<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who gets the page of their big list with a part of its rows (COLLECTION_WINDOW, SOLVED_WINDOW, docs/features/feature_flags.md)
 */
enum CollectionWindowAudience: string
{
    case Nobody = 'nobody';
    case Admins = 'admins';
    case Everybody = 'everybody';

    /**
     * A word nobody knows closes it instead of failing
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Nobody;
    }
}
