<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The one normaliser of a night's place (`league_week_round.place`, J16) - used wherever places are stored, compared or
 * matched (the weeks page, the internal API, the league wizard, ROSTER's venues and title guess): spaces trimmed and
 * collapsed, compared case-insensitively in any script ("Ústí" = "ÚSTÍ"). A place never holds `|` (it separates the
 * event from the place in a roster choice, "<event id>|<place>") nor control characters.
 */
final readonly class LeaguePlaceName
{
    /**
     * As stored and shown - null for none
     */
    public static function normalize(null|string $place): null|string
    {
        $place = trim((string) preg_replace('/\s+/u', ' ', (string) $place));

        return $place === '' ? null : $place;
    }

    /**
     * What two places are compared by - '' for none
     */
    public static function key(null|string $place): string
    {
        return mb_strtolower((string) self::normalize($place));
    }

    /**
     * No `|`, no control characters (a newline included)
     */
    public static function isAllowed(string $place): bool
    {
        return preg_match('/[|\p{Cc}]/u', $place) === 0;
    }
}
