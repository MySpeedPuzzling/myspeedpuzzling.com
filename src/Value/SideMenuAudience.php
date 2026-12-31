<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who has the menu under the page in an app that can show it (SIDE_MENU_IOS, SIDE_MENU_ANDROID), and the bar for phones on
 * the website (PHONE_BAR_WEB), the lists that go down to the keyboard (LISTS_TO_KEYBOARD) and puzzle chess (PUZZLE_CHESS) -
 * docs/features/feature_flags.md
 */
enum SideMenuAudience: string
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
