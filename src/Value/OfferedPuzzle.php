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
     * WHERE fragment, never null: the sale (`$saleAlias` = sold_swapped_item) was of this puzzle, alone or in its box.
     */
    public static function isInSale(string $saleAlias, string $puzzleId): string
    {
        return <<<SQL
({$saleAlias}.puzzle_id = {$puzzleId} OR EXISTS (
        SELECT 1
        FROM sold_swapped_item_box_puzzle other_puzzle
        WHERE other_puzzle.sale_id = {$saleAlias}.id AND other_puzzle.puzzle_id = {$puzzleId}
    ))
SQL;
    }
}
