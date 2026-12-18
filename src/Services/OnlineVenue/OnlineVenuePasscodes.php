<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

/**
 * A new passcode for an online venue (docs/features/online-competitions/venue.md §3): six lower-case letters and digits
 * without look-alikes (no 0/o, 1/l/i) - read aloud on a stream or printed in a box, typed on a phone
 */
final class OnlineVenuePasscodes
{
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    public const int LENGTH = 6;

    public static function generate(): string
    {
        $passcode = '';

        for ($index = 0; $index < self::LENGTH; $index++) {
            $passcode .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $passcode;
    }
}
