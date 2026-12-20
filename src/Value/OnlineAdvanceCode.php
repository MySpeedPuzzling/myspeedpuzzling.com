<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The 4 characters written on a paper beside the closed box (docs/features/online-competitions/venue-parts.md §7): new for
 * each run, so the picture proves its day. No character that looks like another in somebody's handwriting.
 */
final class OnlineAdvanceCode
{
    public const int LENGTH = 4;
    public const string CHARACTERS = 'ACEFHKMNPRTWXY3479';

    public static function generate(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::CHARACTERS[random_int(0, strlen(self::CHARACTERS) - 1)];
        }

        return $code;
    }
}
