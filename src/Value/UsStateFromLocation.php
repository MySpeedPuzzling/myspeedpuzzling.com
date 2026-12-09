<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The backfill's strict reading of a US event's location text (docs/features/us-states.md "Backfill"): the state only
 * when the text ends with `, WI` or `, Wisconsin` - after a trailing `, USA` / `, United States` and a ZIP code are
 * dropped. Anything else (no comma, a city alone, "Wisconsin Dells", two states) is null: a person fills it in.
 */
final class UsStateFromLocation
{
    public static function parse(null|string $location): null|UsState
    {
        if ($location === null) {
            return null;
        }

        $text = trim($location);
        // ", USA", ", U.S.A.", ", United States (of America)", ", US" at the end
        $text = (string) preg_replace('/,\s*(U\.?S\.?A?\.?|United States(?: of America)?)\s*$/iu', '', $text);
        // A ZIP code after the state: "Madison, WI 53703" / "…, WI 53703-1234"
        $text = (string) preg_replace('/\s+\d{5}(?:-\d{4})?\s*$/u', '', $text);
        $text = rtrim($text, " \t.");

        $comma = strrpos($text, ',');

        if ($comma === false) {
            return null;
        }

        $last = trim(substr($text, $comma + 1));

        if ($last === '') {
            return null;
        }

        if (preg_match('/^[A-Za-z]{2}$/', $last) === 1) {
            return UsState::fromCode($last);
        }

        foreach (UsState::cases() as $state) {
            if (strcasecmp($state->label(), $last) === 0) {
                return $state;
            }
        }

        return null;
    }
}
