<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleListInsights;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleListInsights;

/**
 * The viewer decides, never the list owner: a member browsing somebody else's
 * public collection sees tiers, a non-member browsing a member's does not.
 * Difficulty is members-only, so for everyone else it is not even queried.
 */
readonly final class ResolvePuzzleListInsights
{
    public function __construct(
        private GetPuzzleListInsights $getPuzzleListInsights,
        private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
    ) {
    }

    /**
     * @param array<string> $puzzleIds the puzzles listed on the page (duplicates are fine)
     */
    public function forViewer(null|PlayerProfile $viewer, array $puzzleIds): PuzzleListInsights
    {
        $withDifficulty = $viewer?->activeMembership === true;

        return new PuzzleListInsights(
            byPuzzle: $this->getPuzzleListInsights->forPuzzles($puzzleIds, $withDifficulty),
            withDifficulty: $withDifficulty,
        );
    }

    /**
     * The same for a list of puzzle rows (_puzzle_library_item.html.twig), with what is the viewer's own on each: the best
     * solo time and whether they solved it or wish for it. Never the list owner's; nothing for a guest.
     *
     * @param array<string> $puzzleIds the puzzles listed on the page (duplicates are fine)
     */
    public function forRows(null|PlayerProfile $viewer, array $puzzleIds): PuzzleListInsights
    {
        $insights = $this->forViewer($viewer, $puzzleIds);

        return new PuzzleListInsights(
            byPuzzle: $insights->byPuzzle,
            withDifficulty: $insights->withDifficulty,
            myBestTimes: $viewer === null ? [] : $this->getPlayerBestSoloTimes->forPuzzles($viewer->playerId, array_values(array_unique($puzzleIds))),
            viewerStatuses: $this->getUserPuzzleStatuses->byPlayerId($viewer?->playerId),
        );
    }
}
