<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How an artist's name is stored and compared (docs/features/artists/README.md): stored trimmed with inner whitespace
 * collapsed to one space, compared folded (SearchText::fold() - case, accents, apostrophes) - `artist.name_key` holds
 * the folded name and is unique, so "Jan van Haasteren" and "jan  van haasteren" are one artist.
 */
final class ArtistName
{
    public static function clean(string $name): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_scrub($name, 'UTF-8')));
    }

    public static function key(string $name): string
    {
        return SearchText::fold(self::clean($name));
    }
}
