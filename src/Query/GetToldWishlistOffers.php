<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ToldWishlistOffers;
use SpeedPuzzling\Web\Services\WishlistOfferRules;
use SpeedPuzzling\Web\Value\ListingType;

/**
 * The offers a line of the bell is about, as they are now (docs/features/quiet-notices.md)
 */
readonly final class GetToldWishlistOffers
{
    public function __construct(
        private Connection $database,
        private WishlistOfferRules $wishlistOfferRules,
    ) {
    }

    /**
     * WHERE fragment about a row of `notification` of the player bound as `:playerId`: something of it is still there for them.
     * The bell lists and counts by it (GetNotifications).
     */
    public function sqlAnyIsThere(): string
    {
        $isThere = $this->wishlistOfferRules->sqlIsThereFor('told_listing', 'CAST(:playerId AS UUID)');

        return <<<SQL
EXISTS (
    SELECT 1
    FROM told_wishlist_offer told
    INNER JOIN sell_swap_list_item told_listing ON told_listing.id = told.listing_id
    WHERE told.notification_id = notification.id AND {$isThere}
)
SQL;
    }

    public function ofNotification(string $notificationId, string $playerId): null|ToldWishlistOffers
    {
        $isThere = $this->wishlistOfferRules->sqlIsThereFor('told_listing', 'CAST(:playerId AS UUID)');

        /** @var false|array{offers: positive-int, name: string, puzzle_id: string, listing_type: string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    COUNT(*) OVER () AS offers,
    COALESCE(offer.box_name, puzzle.name, '') AS name,
    offer.puzzle_id,
    offer.listing_type
FROM (
    SELECT told_listing.id, told_listing.box_name, told_listing.listing_type, MAX(told.told_at) AS told_at,
        -- Of a box the one they wish for
        CASE WHEN told_listing.box_name IS NULL THEN told_listing.puzzle_id ELSE (ARRAY_AGG(told.puzzle_id ORDER BY told.puzzle_id))[1] END AS puzzle_id
    FROM told_wishlist_offer told
    INNER JOIN sell_swap_list_item told_listing ON told_listing.id = told.listing_id
    WHERE told.notification_id = :notificationId AND {$isThere}
    GROUP BY told_listing.id
) offer
LEFT JOIN puzzle ON puzzle.id = offer.puzzle_id
ORDER BY offer.told_at DESC, offer.id DESC
LIMIT 1
SQL,
            ['notificationId' => $notificationId, 'playerId' => $playerId],
        );

        return $row === false
            ? null
            : new ToldWishlistOffers($row['offers'], $row['name'], $row['puzzle_id'], ListingType::from($row['listing_type']));
    }
}
