<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;

/**
 * The links of an artist page as its editors type them (docs/features/artists/README.md "P6"): one address per line,
 * empty lines and repeats dropped, at most Artist::MAX_LINKS, and **every one must pass the rule of the links the page
 * shows** (ArtistPageStats::safeLinks() - http(s) with a host) unchanged: a refused one is an error, never silently
 * dropped.
 */
final class ArtistProfileLinks
{
    /**
     * @return list<string>
     */
    public static function fromText(null|string $text): array
    {
        $links = [];

        foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && in_array($line, $links, true) === false) {
                $links[] = $line;
            }
        }

        return $links;
    }

    /**
     * @param list<string> $links
     *
     * @return list<string>
     *
     * @throws InvalidArtistProfile
     */
    public static function fromList(array $links): array
    {
        $checked = [];

        foreach ($links as $link) {
            $link = trim($link);

            if ($link === '' || in_array($link, $checked, true)) {
                continue;
            }

            if (ArtistClaimInput::isSafeUrl($link) === false) {
                throw new InvalidArtistProfile(InvalidArtistProfile::INVALID_LINK);
            }

            $checked[] = $link;
        }

        if (count($checked) > Artist::MAX_LINKS) {
            throw new InvalidArtistProfile(InvalidArtistProfile::TOO_MANY_LINKS);
        }

        return $checked;
    }
}
