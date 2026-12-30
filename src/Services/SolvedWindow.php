<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page "Solved puzzles" comes with: every one, or - a big list, for its owner - a part (Services\ListWindow)
 */
readonly final class SolvedWindow
{
    public function __construct(
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private ListWindow $listWindow,
        private string $solvedWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<SolvedPuzzleOverview>
     */
    public function rowsOf(string $ownerId, bool $isOwn, Request $request): CollectionPageRows
    {
        if ($isOwn && $this->listWindow->isOpenFor($this->solvedWindowAudience)) {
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
