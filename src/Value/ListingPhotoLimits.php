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

    /**
     * The public key of a photo shown on a listing - under the player's public directory, like their finish photos
     * (deleted with the account by the `players/<id>/` prefix)
     */
    public static function pathFor(string $playerId, string $listingId): string
    {
        return sprintf('players/%s/listing-%s-%s.jpg', strtolower($playerId), strtolower($listingId), bin2hex(random_bytes(8)));
    }
}
