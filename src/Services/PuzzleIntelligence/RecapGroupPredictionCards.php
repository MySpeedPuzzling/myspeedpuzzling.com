<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Query\GetGroupShownPrediction;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\RecapGroupPredictionCard;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\Insights\LineUpEstimateSource;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * The recap's pair/team card (D6, docs/features/pair-team-predictions/README.md): the frozen prediction
 * (GetGroupShownPrediction - 1 statement) and, for a member of the line-up, its next try together (the forward path -
 * 1 statement, LineUpEstimateSource::estimatesFor(), which answers nothing for a viewer outside the line-up or with a
 * block) → RecapGroupPredictionCardBuilder. Who may see what is the controller's call (AddedTimeRecapController).
 */
readonly final class RecapGroupPredictionCards
{
    public function __construct(
        private GetGroupShownPrediction $getGroupShownPrediction,
        private LineUpEstimateSource $lineUpEstimateSource,
        private RecapGroupPredictionCardBuilder $builder,
    ) {
    }

    /**
     * @param bool $full the whole card (basis line, next try) - a member of the line-up or an admin
     */
    public function forSolve(SolvedPuzzleDetail $solve, PlayerProfile $viewer, bool $full): null|RecapGroupPredictionCard
    {
        $lineUp = self::lineUpOf($solve);

        if ($lineUp === null || $solve->time === null) {
            return null;
        }

        $predicted = $this->getGroupShownPrediction->ofTime($solve->timeId, $solve->puzzleId);
        $nextTry = $full && $solve->isOwnedBy($viewer->playerId)
            ? ($this->lineUpEstimateSource->estimatesFor($viewer, $lineUp, [$solve->puzzleId])[$solve->puzzleId] ?? null)
            : null;

        return $this->builder->build($predicted, $solve->time, $lineUp->size, $nextTry, $full, self::guestNamesOf($solve));
    }

    /**
     * The guests of the result's pair/team (no account - no solo times), as the owner typed them. Only a result added
     * through the add handler has a frozen row (GroupShownPredictor) - never an imported one with unclaimed people
     *
     * @return list<string>
     */
    public static function guestNamesOf(SolvedPuzzleDetail $solve): array
    {
        $names = [];

        foreach ($solve->players ?? [] as $puzzler) {
            if ($puzzler->playerId === null && $puzzler->playerName !== null) {
                $names[] = $puzzler->playerName;
            }
        }

        return $names;
    }

    /**
     * The result's exact set of people (its pair/team): the tracker and every registered puzzler, guests counted
     */
    public static function lineUpOf(SolvedPuzzleDetail $solve): null|LineUp
    {
        if ($solve->players === null || $solve->teamId === null) {
            return null;
        }

        $playerIds = [$solve->playerId];
        $guests = 0;

        foreach ($solve->players as $puzzler) {
            if ($puzzler->playerId !== null) {
                $playerIds[] = $puzzler->playerId;
            } else {
                $guests++;
            }
        }

        $lineUp = LineUp::create(teamId: $solve->teamId, playerIds: $playerIds, guestCount: $guests, name: null, members: []);

        return $lineUp->size >= 2 ? $lineUp : null;
    }
}
