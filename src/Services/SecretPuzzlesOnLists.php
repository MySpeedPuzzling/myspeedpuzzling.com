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

    private function sqlNotHidden(string $puzzleIdColumn): string
    {
        // The moment is written in: the counts bind none, and nobody can forget it
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        // Sets that do not depend on the item, here and above: with an EXISTS per item the planner's estimate for a big library
        // passes the limit of the just-in-time compilation (2 -> 50 ms). Neither id is ever null; custom_puzzle_hidden serves it
        return "{$puzzleIdColumn} NOT IN (SELECT hidden_puzzle.id FROM puzzle hidden_puzzle WHERE hidden_puzzle.hide_until > '{$now}'::timestamp)";
    }
}
