<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;

/**
 * A puzzle kept hidden (`puzzle.hide_until` ahead) can stand on a player's list: whoever has the box of a placeholder hidden
 * by hand opens its page and puts it there (docs/ravensburger-puzzle-month.md). It is in no list for anybody else
 * (docs/features/puzzle-approvals.md "Hidden until"), so a player's lists show it to their owner alone until its moment - the
 * rows, their number and the API alike, and nothing says that one is missing.
 *
 * The list queries embed the fragments below (leading " AND", or empty for the owner), so a page, its count and the API answer
 * the same; a query for the one item somebody has just changed has no need of them (whoever adds a puzzle to a shared collection
 * knows it). No signed-in viewer (guests, cron, consumers) = somebody else. The puzzle's EAN and brand code are nobody's on a
 * list, not the owner's either: {@see \SpeedPuzzling\Web\Value\PuzzleSecrecy::sqlCodes()}.
 *
 * **An offer of a whole box** (docs/features/multi-box/README.md "Offering a whole box") is hidden as a whole while any of its
 * puzzles is: sqlOffer(), sqlOfferForAnybody(), sqlOnSellSwapListOf(). With
 * only the picture of a puzzle hidden the offer stays, but that puzzle is like one nobody knows of yet: no filter, search
 * or number finds the offer by it (sqlFoundBy()).
 */
readonly final class SecretPuzzlesOnLists
{
    public function __construct(
        private CollectionAccess $collectionAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For a list of `$ownerId`: keeps the rows whose puzzle (`$puzzleIdColumn`) this viewer may see there.
     */
    public function sqlOnListOf(string $ownerId, string $puzzleIdColumn): string
    {
        return $this->collectionAccess->viewerId() === strtolower($ownerId) ? '' : " AND {$this->sqlNotHidden($puzzleIdColumn)}";
    }

    /**
     * For the items of collections (`$itemAlias` = collection_item): whose collection it is stands in the row. An
     * organization's collection is its team's and its librarians', like everything else on it (CollectionAccess). Empty for
     * `$ownerId`, when all of the items are theirs.
     */
    public function sqlInCollections(string $itemAlias, null|string $ownerId = null): string
    {
        if ($ownerId !== null && $this->collectionAccess->viewerId() === strtolower($ownerId)) {
            return '';
        }

        $shown = [$this->sqlNotHidden("{$itemAlias}.puzzle_id")];
        // A valid uuid, else null (CollectionAccess::viewerId())
        $viewerId = $this->collectionAccess->viewerId();

        if ($viewerId !== null) {
            $viewer = "'{$viewerId}'::uuid";
            $onTeam = CollectionAccess::sqlOnTeam('club_collection.organization_id', $viewer);
            $shown[] = "{$itemAlias}.player_id = {$viewer}";
            $shown[] = <<<SQL
{$itemAlias}.collection_id IN (
        SELECT club_collection.id FROM collection club_collection
        WHERE club_collection.organization_id IS NOT NULL AND (
            {$onTeam}
            OR EXISTS (SELECT 1 FROM collection_librarian WHERE collection_librarian.collection_id = club_collection.id AND collection_librarian.player_id = {$viewer})
        )
    )
SQL;
        }

        return ' AND (' . implode(' OR ', $shown) . ')';
    }

    /**
     * For offers on the marketplace (`$itemAlias` = sell_swap_list_item): one with a hidden puzzle is its seller's alone.
     */
    public function sqlOffer(string $itemAlias): string
    {
        // A valid uuid, else null (CollectionAccess::viewerId())
        $viewerId = $this->collectionAccess->viewerId();

        return $viewerId === null
            ? " AND {$this->sqlNoneHidden($itemAlias)}"
            : " AND ({$this->sqlNoneHidden($itemAlias)} OR {$itemAlias}.player_id = '{$viewerId}'::uuid)";
    }

    /**
     * For the sell/swap list of `$ownerId` (`$itemAlias` = sell_swap_list_item), as sqlOnListOf().
     */
    public function sqlOnSellSwapListOf(string $ownerId, string $itemAlias): string
    {
        return $this->collectionAccess->viewerId() === strtolower($ownerId) ? '' : " AND {$this->sqlNoneHidden($itemAlias)}";
    }

    /**
     * The same for an answer everybody gets alike (a cached one, the sitemap): without the seller's own.
     */
    public function sqlOfferForAnybody(string $itemAlias): string
    {
        // Arrays read once instead of the NOT IN of the others: the events with sellers join the listings once per event, and
        // there the planner counts the NOT IN's set into every round and scans all listings each time (2 -> 14 ms)
        return " AND {$itemAlias}.puzzle_id <> ALL (ARRAY({$this->sqlStillHidden()}))"
            . " AND {$itemAlias}.id <> ALL (ARRAY({$this->sqlBoxOffersWith($this->sqlStillHidden())}))";
    }

    /**
     * For what finds an offer by one of its puzzles (`$pairAlias` = OfferedPuzzle::pairs()): never a box by a puzzle that is
     * hidden or whose picture is, for its seller neither - it counts as one nobody knows of. An offer of that one puzzle is
     * found as ever.
     */
    public function sqlFoundBy(string $pairAlias): string
    {
        return " AND ({$pairAlias}.of_box = false OR {$pairAlias}.puzzle_id NOT IN ({$this->sqlStillHidden(orPicture: true)}))";
    }

    /**
     * The seller's photos of a box (`$listingIdColumn`) show every puzzle of it: none while the picture of one is hidden. Of
     * the first puzzle the caller asks itself, it reads that one anyway.
     */
    public function sqlNoPictureInBoxHidden(string $listingIdColumn): string
    {
        return " AND {$listingIdColumn} NOT IN ({$this->sqlBoxOffersWith($this->sqlStillHidden(orPicture: true))})";
    }

    private function sqlNoneHidden(string $itemAlias): string
    {
        return "({$this->sqlNotHidden("{$itemAlias}.puzzle_id")} AND {$itemAlias}.id NOT IN ({$this->sqlBoxOffersWith($this->sqlStillHidden())}))";
    }

    private function sqlNotHidden(string $puzzleIdColumn): string
    {
        // Sets that do not depend on the item, here and above: with an EXISTS per item the planner's estimate for a big library
        // passes the limit of the just-in-time compilation (2 -> 50 ms). Neither id is ever null
        return "{$puzzleIdColumn} NOT IN ({$this->sqlStillHidden()})";
    }

    /**
     * The offers of a box with one of these puzzles besides the first one.
     */
    private function sqlBoxOffersWith(string $puzzles): string
    {
        return "SELECT hidden_in_box.listing_id FROM sell_swap_list_item_box_puzzle hidden_in_box WHERE hidden_in_box.puzzle_id IN ({$puzzles})";
    }

    /**
     * The few puzzles hidden right now (custom_puzzle_hidden serves it).
     */
    private function sqlStillHidden(bool $orPicture = false): string
    {
        // The moment is written in: the counts bind none, and nobody can forget it
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $picture = $orPicture ? " OR hidden_puzzle.hide_image_until > '{$now}'::timestamp" : '';

        return "SELECT hidden_puzzle.id FROM puzzle hidden_puzzle WHERE hidden_puzzle.hide_until > '{$now}'::timestamp{$picture}";
    }
}
