<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The code a second device types to join a participant's personal link (docs/features/online-competitions/venue.md §4,
 * OnlinePairingCode): six characters from 31 without look-alikes (no 0, O, 1, I, L) - about 887 million codes, valid for
 * ten minutes and once, typed at a rate-limited page. Typed in any case, with spaces or dashes.
 */
final class OnlinePairingCodeText
{
    public const int LENGTH = 6;
    public const int VALID_SECONDS = 600;
    public const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $code = '';

        for ($index = 0; $index < self::LENGTH; $index++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /**
     * The code as typed, made comparable - null when it can not be one
     */
    public static function normalize(string $typed): null|string
    {
        $code = strtoupper((string) preg_replace('/[\s\-]+/u', '', $typed));

        return preg_match('/^[' . self::ALPHABET . ']{' . self::LENGTH . '}$/D', $code) === 1 ? $code : null;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
