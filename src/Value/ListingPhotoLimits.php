<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Photos shown on a sell/swap listing (docs/features/collections/home-collection/README.md "On a listing", D3): public
 * copies of photos of the seller's own copy, at most as many as one collection item holds.
 */
final class ListingPhotoLimits
{
    public const int MAX_PER_LISTING = CopyPhotoLimits::MAX_PER_ITEM;

    /** Where every player's public objects live - listing photos among avatars and finish photos */
    public const string PUBLIC_PREFIX = 'players/';

    private const string PATH_PATTERN = '~^players/[0-9a-f-]{36}/listing-[0-9a-f-]{36}-[0-9a-f]{16}\\.jpg$~';

    /**
     * The public key of a photo shown on a listing - under the player's public directory, like their finish photos
     * (deleted with the account by the `players/<id>/` prefix)
     */
    public static function pathFor(string $playerId, string $listingId): string
    {
        return sprintf('players/%s/listing-%s-%s.jpg', strtolower($playerId), strtolower($listingId), bin2hex(random_bytes(8)));
    }

    /**
     * Whether a key was made by pathFor() - the daily prune picks the listing photos out of PUBLIC_PREFIX by it
     */
    public static function isListingPhotoPath(string $path): bool
    {
        return preg_match(self::PATH_PATTERN, $path) === 1;
    }
}
