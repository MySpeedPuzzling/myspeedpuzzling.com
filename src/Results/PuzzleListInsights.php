<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Difficulty tier and solve count per puzzle for the puzzle-list pages
 * (collections, wishlist, unsolved, solved, sell/swap, lend/borrow). The tier
 * is only loaded for a viewer with an active membership - everyone else sees
 * no difficulty in a list (and no lock in its place), and `withDifficulty` is the one switch templates read for
 * the icon, the item's data-difficulty-tier and the filter chips alike. A page that draws puzzle rows
 * (ResolvePuzzleListInsights::forRows()) also has the viewer's own best solo times and statuses.
 */
readonly final class PuzzleListInsights
{
    /**
     * @param array<string, PuzzleListInsight> $byPuzzle
     * @param array<string, int> $myBestTimes the viewer's best solo time in seconds by puzzle
     */
    public function __construct(
        public array $byPuzzle,
        public bool $withDifficulty,
        public array $myBestTimes = [],
        public null|UserPuzzleStatuses $viewerStatuses = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function templateParameters(): array
    {
        return [
            'puzzle_insights' => $this->byPuzzle,
            'insights_with_difficulty' => $this->withDifficulty,
            // Only on a page of rows: the ranking of a comparison and the exports read neither
            ...($this->viewerStatuses === null ? [] : ['my_best_times' => $this->myBestTimes, 'viewer_statuses' => $this->viewerStatuses]),
        ];
    }
}
