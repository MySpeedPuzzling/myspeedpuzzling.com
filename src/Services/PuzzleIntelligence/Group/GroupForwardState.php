<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

/**
 * What the forward path cannot read live cheaply, as of the fit (GroupPredictionModel::forwardState()) - the running
 * sums the replay keeps, after the last result, keyed by the GroupResultSet's numbering (GroupResultSet::$teamIds,
 * $playerIds, $puzzleIds give the ids). Sums, not effects: GroupPredictionModel::predictRow() fades them to the moment
 * it predicts for and shrinks them with the fit's κ. Stored daily by GroupForwardStateWriter.
 */
final class GroupForwardState
{
    /**
     * @param array<int, array{0: float, 1: float, 2: float, 3: int}> $teams weight sum, weighted residual sum (both as of the last solve), last solve (epoch seconds), predictable results
     * @param array<int, array{0: int, 1: float, 2: int, 3: float}> $members results and residual sum over all their pairs/teams, then over the all-known ones
     * @param array<int, array{0: float, 1: float, 2: float}> $puzzles H3 (only with the part on): weight, net residual sum (as of the last update), last update
     */
    public function __construct(
        public readonly array $teams,
        public readonly array $members,
        public readonly array $puzzles,
    ) {
    }
}
