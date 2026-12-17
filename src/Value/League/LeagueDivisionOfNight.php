<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Which division a night's name speaks of ("Week 1 · Relaxed"): the division named in it as whole words, in any case -
 * "Relaxed Plus" before "Relaxed". None named = null, the organiser chooses; a league's only division needs no name.
 */
final class LeagueDivisionOfNight
{
    /**
     * @param array<string, string> $divisions id => name
     */
    public static function of(string $nightName, array $divisions): null|string
    {
        if (count($divisions) === 1) {
            return (string) array_key_first($divisions);
        }

        $found = null;
        $length = 0;

        foreach ($divisions as $id => $name) {
            $name = trim($name);

            if (mb_strlen($name) > $length && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $nightName) === 1) {
                $found = (string) $id;
                $length = mb_strlen($name);
            }
        }

        return $found;
    }
}
