<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one rule "the player wishes for this puzzle" (docs/features/collections/types-and-look.md "The Wishlist type"):
 * it is on their built-in wishlist, or an open item of a collection whose type counts as a wishlist
 * (CollectionType::countsAsWished()). On both, or on several, it is one wish.
 *
 * Everything that asks whether somebody wishes for a puzzle uses it: the marketplace's "On your wishlist", the offers,
 * who could lend it, "Ask to borrow", the badge. Only ever about the person asking - what somebody else may see of a
 * player's wishes is the page of that wishlist or collection, never this rule. A statement about the built-in wishlist
 * itself (the list, its count, its heart) reads wish_list_item alone - WishlistReadersAreClassifiedTest lists them.
 *
 * condition() for SQL, pairs() to join everybody's wishes; UserPuzzleStatuses::isWished() is the same in PHP.
 */
final class WishedPuzzle
{
    /**
     * WHERE / SELECT fragment, never null: the player wishes for the puzzle. Both arguments are SQL - a parameter or a
     * column (`:viewerId`, `ssli.puzzle_id`).
     *
     * One EXISTS over both places, not two joined by OR: the planner turns it into a semi join and starts at the
     * player's few wishes, an OR over two subqueries is run per row.
     */
    public static function condition(string $playerId, string $puzzleId): string
    {
        $wishlists = self::wishlistTypes();
        $open = OpenCollectionItem::joinedCondition('wished_item', 'wish_collection');

        return <<<SQL
EXISTS (
        SELECT 1
        FROM (
            SELECT wli.puzzle_id
            FROM wish_list_item wli
            WHERE wli.player_id = {$playerId}
            UNION ALL
            SELECT wished_item.puzzle_id
            FROM collection wish_collection
            JOIN collection_item wished_item ON wished_item.collection_id = wish_collection.id
            WHERE wish_collection.player_id = {$playerId} AND wish_collection.type IN ({$wishlists}) AND {$open}
        ) wish
        WHERE wish.puzzle_id = {$puzzleId}
    )
SQL;
    }

    /**
     * The same as a table for FROM / JOIN (`{pairs()} wish`): `player_id`, `puzzle_id` and `wished_at`. Wished for on several
     * lists it stands there once for each.
     */
    public static function pairs(): string
    {
        $wishlists = self::wishlistTypes();
        $open = OpenCollectionItem::joinedCondition('wished_item', 'wish_collection');

        return <<<SQL
(
        SELECT wli.player_id, wli.puzzle_id, wli.added_at AS wished_at
        FROM wish_list_item wli
        UNION ALL
        SELECT wish_collection.player_id, wished_item.puzzle_id, wished_item.added_at AS wished_at
        FROM collection wish_collection
        JOIN collection_item wished_item ON wished_item.collection_id = wish_collection.id
        WHERE wish_collection.player_id IS NOT NULL AND wish_collection.type IN ({$wishlists}) AND {$open}
    )
SQL;
    }

    private static function wishlistTypes(): string
    {
        return implode(', ', array_map(
            static fn (CollectionType $type): string => "'{$type->value}'",
            CollectionType::which(static fn (CollectionType $type): bool => $type->countsAsWished()),
        ));
    }

    /**
     * The same about an offer: the player wishes for a puzzle of it - of a box any of its puzzles. `$found` = which of them
     * it may be found by, SecretPuzzlesOnLists::sqlFoundBy('offered').
     */
    public static function inOffer(string $playerId, string $listingId, string $found): string
    {
        $pairs = OfferedPuzzle::pairs();
        $wished = self::condition($playerId, 'offered.puzzle_id');

        return <<<SQL
EXISTS (
        SELECT 1
        FROM {$pairs} offered
        WHERE offered.listing_id = {$listingId}{$found} AND {$wished}
    )
SQL;
    }
}
