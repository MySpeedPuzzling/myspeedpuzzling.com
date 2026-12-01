<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Results\ArtistPageStats;

/**
 * The one check of what a player types into a claim / a request of an artist page (docs/features/artists/README.md
 * "P6") - the handlers call it, the forms show its refusals.
 */
final class ArtistClaimInput
{
    /**
     * @throws ArtistClaimRefused
     */
    public static function note(string $note): string
    {
        $note = trim(str_replace("\r\n", "\n", $note));

        if ($note === '') {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOTE_REQUIRED);
        }

        if (mb_strlen($note) > ArtistClaim::MAX_NOTE_LENGTH) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOTE_TOO_LONG);
        }

        return $note;
    }

    /**
     * An address that shows who the player is - optional; http(s) with a host only, by the rule of the links an artist
     * page shows (ArtistPageStats::safeLinks()), so the admin's queue never links anything else.
     *
     * @throws ArtistClaimRefused
     */
    public static function proofUrl(null|string $url): null|string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }

        if (mb_strlen($url) > ArtistClaim::MAX_PROOF_URL_LENGTH || self::isSafeUrl($url) === false) {
            throw new ArtistClaimRefused(ArtistClaimRefused::PROOF_URL_INVALID);
        }

        return $url;
    }

    /**
     * @throws ArtistClaimRefused
     */
    public static function proposedName(string $name): string
    {
        $name = ArtistName::clean($name);

        if ($name === '' || ArtistName::key($name) === '') {
            throw new ArtistClaimRefused(ArtistClaimRefused::NAME_REQUIRED);
        }

        if (mb_strlen($name) > Artist::MAX_NAME_LENGTH) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NAME_TOO_LONG);
        }

        return $name;
    }

    /**
     * One address passes the artist page's link rule unchanged.
     */
    public static function isSafeUrl(string $url): bool
    {
        $safe = ArtistPageStats::safeLinks([$url]);

        return count($safe) === 1 && $safe[0]['url'] === $url;
    }
}
