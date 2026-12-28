<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who gets the dark look (DARK_MODE, docs/features/feature_flags.md)
 */
enum DarkModeAudience: string
{
    case Nobody = 'nobody';
    case Admins = 'admins';
    case Everybody = 'everybody';

    /**
     * Every page asks, so a word nobody knows closes it instead of failing
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Nobody;
    }
}
