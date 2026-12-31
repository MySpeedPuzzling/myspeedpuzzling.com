<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * Is an offer there for somebody who wishes for its puzzle (docs/features/quiet-notices.md)? Asked when they are told, when the push
 * goes out and whenever the line is listed or counted - by jobs and workers too, so the reader is named here and never the
 * viewer of a request.
 *
 * On the marketplace, not reserved, not their own, no block either way, the seller not banned there, no secret puzzle, still
 * wished for, and within reach: the seller ships to the reader's country or lives in it. A reader without a country is told of
 * all. A private seller's offer is on the marketplace like any other - the line names nobody.
 */
readonly final class WishlistOfferRules
{
    public function __construct(
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @param string $listing alias of sell_swap_list_item
     * @param string $readerId SQL, a parameter or a column
     */
    public function sqlIsThereFor(string $listing, string $readerId): string
    {
        $noSecret = $this->secretPuzzlesOnLists->sqlOfferForAnybody($listing);
        $isWished = WishedPuzzle::inOffer($readerId, "{$listing}.id", $this->secretPuzzlesOnLists->sqlFoundBy('offered'));

        return <<<SQL
{$listing}.published_on_marketplace = true
    AND {$listing}.reserved = false
    AND {$listing}.player_id <> {$readerId}{$noSecret}
    AND NOT EXISTS (
        SELECT 1 FROM user_block between_them
        WHERE (between_them.blocker_id = {$readerId} AND between_them.blocked_id = {$listing}.player_id)
            OR (between_them.blocker_id = {$listing}.player_id AND between_them.blocked_id = {$readerId})
    )
    AND EXISTS (
        SELECT 1
        FROM player offer_seller
        INNER JOIN player offer_reader ON offer_reader.id = {$readerId}
        WHERE offer_seller.id = {$listing}.player_id
            AND offer_seller.marketplace_banned = false
            AND (
                offer_reader.country IS NULL
                OR offer_seller.country = offer_reader.country
                OR COALESCE((offer_seller.sell_swap_list_settings->'shipping_countries')::jsonb @> to_jsonb(offer_reader.country::text), false)
            )
    )
    AND {$isWished}
SQL;
    }
}
