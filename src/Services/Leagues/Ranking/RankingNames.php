<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

/**
 * Two names of a ranking compared (docs/features/leagues/ranking.md "Who is who"). Pure, over ParticipantNameKey's keys -
 * the key itself is shared with the seasons' imports and stays as it is.
 */
final class RankingNames
{
    /**
     * The same for "robin vale" and "vale robin".
     */
    public static function anyOrder(string $nameKey): string
    {
        $words = explode(' ', $nameKey);
        sort($words);

        return implode(' ', $words);
    }

    /**
     * "Vale, Robin" as people say it: "Robin Vale". "Robin Vale, Jr." and a name without a comma stay.
     */
    public static function turned(string $name): string
    {
        if (preg_match('/^([^,]+),\s*([^,]+)$/u', $name, $parts) !== 1 || preg_match('/^(?:jr|sr|ml|st|ii|iii|iv|phd|ph\.d|mudr|ing|csc)\.?$/iu', trim($parts[2])) === 1) {
            return $name;
        }

        return trim($parts[2]) . ' ' . trim($parts[1]);
    }

    /**
     * "Vale Robin", in a list that has the surname first. Longer names are left alone: nobody can tell where the surname ends.
     */
    public static function surnameLast(string $name): string
    {
        $words = explode(' ', $name);

        return count($words) === 2 ? $words[1] . ' ' . $words[0] : $name;
    }

    /**
     * Whether one is the other with a typo put right or a name added ("Ana Vale" and "Anna Vale", "Anna" and "Anna Vale") -
     * the same row of a list or the same participant then means the same person.
     */
    public static function alike(string $nameKey, string $otherKey): bool
    {
        $words = explode(' ', $nameKey);
        $others = explode(' ', $otherKey);

        if (count($words) > count($others)) {
            [$words, $others] = [$others, $words];
        }

        foreach ($words as $word) {
            $found = null;

            foreach ($others as $index => $other) {
                if (self::typo($word, $other)) {
                    $found = $index;

                    break;
                }
            }

            if ($found === null) {
                return false;
            }

            unset($others[$found]);
        }

        return true;
    }

    private static function typo(string $word, string $other): bool
    {
        // Initials are no typo of one another
        return $word === $other || (min(mb_strlen($word), mb_strlen($other)) >= 3 && levenshtein($word, $other) <= (mb_strlen($word) >= 8 ? 2 : 1));
    }
}
