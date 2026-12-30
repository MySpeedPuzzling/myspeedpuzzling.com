<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\OpenedLibraryList;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page "Solved puzzles" comes with: every one, or - a big list - a part (Services\ListWindow). One
 * switch for its owner, another one for everybody else who may see it
 */
readonly final class SolvedWindow
{
    public function __construct(
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private ListWindow $listWindow,
        private string $solvedWindowAudience,
        private string $visitorListsWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<SolvedPuzzleOverview>
     */
    public function rowsOf(OpenedLibraryList $opened, Request $request): CollectionPageRows
    {
        $ownerId = $opened->owner->playerId;
        if ($this->listWindow->isOpenFor($opened->isOwn() ? $this->solvedWindowAudience : $this->visitorListsWindowAudience)) {
            $rows = $this->listWindow->rowsOf(
                $this->getPlayerSolvedPuzzles->puzzleIdsOf($ownerId),
                fn (array $ids): array => $this->getPlayerSolvedPuzzles->allByPlayerId($ownerId, $ids),
                $request,
            );

            if ($rows !== null) {
                return $rows;
            }
        }

        $items = $this->getPlayerSolvedPuzzles->allByPlayerId($ownerId);

        return new CollectionPageRows(array_column($items, 'puzzleId'), $items);
    }
}
