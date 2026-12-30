<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one rule "this puzzle is in this offer" (docs/features/multi-box/README.md "Offering a whole box"): an offer of a
 * whole box has its first puzzle in `sell_swap_list_item.puzzle_id` and the others in `sell_swap_list_item_box_puzzle`,
 * a sale the same (`sold_swapped_item`, `sold_swapped_item_box_puzzle`). An offer of one puzzle has no other rows.
 *
 * Everything that asks which offers there are of a puzzle uses it - OfferReadersAreClassifiedTest lists who does not and
 * why. Who may see the offer, and by which of its puzzles it may be found, is {@see \SpeedPuzzling\Web\Services\SecretPuzzlesOnLists}.
 */
final class OfferedPuzzle
{
    /**
     * A table for FROM / JOIN (`{pairs()} offered`): one row per offer and puzzle - `listing_id`, `puzzle_id` and `of_box`.
     * A puzzle stands once in an offer (the first one is never among the others), so no offer is counted twice.
     *
     * A plain UNION ALL: a condition on the puzzle or the offer goes into both halves, each with an index of its own.
     */
    public static function pairs(): string
    {
        return <<<'SQL'
(
        SELECT first_puzzle.id AS listing_id, first_puzzle.puzzle_id, first_puzzle.box_name IS NOT NULL AS of_box
        FROM sell_swap_list_item first_puzzle
        UNION ALL
        SELECT other_puzzle.listing_id, other_puzzle.puzzle_id, true AS of_box
        FROM sell_swap_list_item_box_puzzle other_puzzle
    )
SQL;
    }

    /**
     * The same for sales (`{salePairs()} sold`): one row per sale and puzzle - `sale_id`, `puzzle_id`.
     */
    public static function salePairs(): string
    {
        return <<<'SQL'
(
        SELECT first_puzzle.id AS sale_id, first_puzzle.puzzle_id
        FROM sold_swapped_item first_puzzle
        UNION ALL
        SELECT other_puzzle.sale_id, other_puzzle.puzzle_id
        FROM sold_swapped_item_box_puzzle other_puzzle
    )
SQL;
    }

    /**
     * The puzzle a row about an offer or a sale describes: its own one, of a whole box the first that may be shown (null when
     * none may) - the same one as GetOfferedBoxes and the public API. Needs the parameter `:now`.
     *
     * @param string $row the alias of `sell_swap_list_item` or `sold_swapped_item`
     * @param 'sell_swap_list_item_box_puzzle'|'sold_swapped_item_box_puzzle' $others
     */
    public static function sqlDescribedBy(string $row, string $others): string
    {
        $owner = $others === 'sold_swapped_item_box_puzzle' ? 'sale_id' : 'listing_id';

        return <<<SQL
CASE WHEN {$row}.box_name IS NULL THEN {$row}.puzzle_id ELSE (
        SELECT shown.id
        FROM (
            SELECT {$row}.puzzle_id, 0 AS position
            UNION ALL
            SELECT other_puzzle.puzzle_id, other_puzzle.position FROM {$others} other_puzzle WHERE other_puzzle.{$owner} = {$row}.id
        ) inside
        JOIN puzzle shown ON shown.id = inside.puzzle_id
        WHERE COALESCE(GREATEST(shown.hide_until, shown.hide_image_until) <= :now::timestamp, true)
        ORDER BY inside.position, shown.id
        LIMIT 1
    ) END
SQL;
    }

    /**
     * What a search field finds a whole box by: one stored key (`search_names`, `search_codes`) of all its puzzles.
     *
     * @param string $listingId the offer's id, a column
     * @param string $foundBy SecretPuzzlesOnLists::sqlFoundBy('offered'): never by a hidden puzzle
     */
    public static function sqlSearchKeyOfBox(string $key, string $listingId, string $foundBy): string
    {
        $pairs = self::pairs();

        return <<<SQL
(
        SELECT string_agg(in_box.{$key}, '' ORDER BY in_box.id)
        FROM {$pairs} offered
        JOIN puzzle in_box ON in_box.id = offered.puzzle_id
        WHERE offered.listing_id = {$listingId}{$foundBy}
    )
SQL;
    }
}
