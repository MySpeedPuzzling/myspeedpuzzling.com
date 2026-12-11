<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Artist;

/**
 * How an artist's name is stored and compared (docs/features/artists/README.md): stored trimmed with inner whitespace
 * collapsed to one space, compared folded (SearchText::fold() - case, accents, apostrophes) - `artist.name_key` holds
 * the folded name and is unique, so "Jan van Haasteren" and "jan  van haasteren" are one artist.
 */
final class ArtistName
{
    // The moderators' artist tools (rename, merge, delete) wait for each other - rare, and a merge of A into B next
    // to a merge of B into C must never interleave
    public const string LOCK_KEY = 'artist-catalogue';

    public static function clean(string $name): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_scrub($name, 'UTF-8')));
    }

    public static function key(string $name): string
    {
        return SearchText::fold(self::clean($name));
    }

    /**
     * An artist's other names as stored: cleaned, empty ones and ones folding equal to the main name or to an earlier
     * one dropped, at most Artist::MAX_OTHER_NAMES (the first ones), each cut to Artist::MAX_NAME_LENGTH.
     *
     * @param list<string> $names
     * @return list<string>
     */
    public static function cleanOthers(array $names, string $mainName): array
    {
        $seen = [self::key($mainName) => true];
        $cleaned = [];

        foreach ($names as $name) {
            $name = mb_substr(self::clean($name), 0, Artist::MAX_NAME_LENGTH);
            $key = SearchText::fold($name);

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $cleaned[] = $name;

            if (count($cleaned) === Artist::MAX_OTHER_NAMES) {
                break;
            }
        }

        return $cleaned;
    }

    /**
     * The `artist.other_name_keys` value of the names: "\nkey\nkey2\n", '' for none.
     *
     * @param list<string> $names
     */
    public static function keysLine(array $names): string
    {
        $keys = array_values(array_unique(array_filter(array_map(self::key(...), $names), static fn (string $key): bool => $key !== '')));

        return $keys === [] ? '' : "\n" . implode("\n", $keys) . "\n";
    }

    /**
     * SQL: the artist (alias) has a name - main or other - whose folded key contains :param (a LIKE pattern,
     * likePattern()).
     */
    public static function sqlMatches(string $alias, string $param): string
    {
        return "({$alias}.name_key LIKE :{$param} OR {$alias}.other_name_keys LIKE :{$param})";
    }

    /**
     * The LIKE pattern of "contains the folded query".
     */
    public static function likePattern(string $key): string
    {
        return '%' . addcslashes($key, '%_\\') . '%';
    }

    /**
     * The first of the artist's other names whose key contains the folded query - shown as "also: …" when the main
     * name does not contain it. Null when the main name matches, or for an empty query.
     *
     * @param list<string> $otherNames
     */
    public static function matchedOtherName(string $mainName, array $otherNames, string $query): null|string
    {
        $key = self::key($query);

        if ($key === '' || SearchText::foldedContains(self::key($mainName), $key)) {
            return null;
        }

        foreach ($otherNames as $otherName) {
            if (SearchText::foldedContains(self::key($otherName), $key)) {
                return $otherName;
            }
        }

        return null;
    }
}
