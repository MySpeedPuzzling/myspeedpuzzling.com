<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\League\Ranking\RankingResolvedRules;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\LeagueField;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPointFacts;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * The points of one round by the leagues' own scoring strategy, everybody who started compared with everybody else. Pure.
 * Whoever did not start gets no line; a round not finished is what the strategy makes of it.
 */
final class RankingRoundPoints
{
    /**
     * @param array<string, RoundEntryResult> $results entry id => result
     *
     * @return array<string, RankingPointFacts> entry id => points and place; empty when the organiser gives the points
     */
    public static function of(RankingResolvedRules $rules, string $roundId, null|int $minutesLimit, array $results): array
    {
        $mode = $rules->scoringMode();

        if ($mode === null) {
            return [];
        }

        $params = $rules->scoring->params;
        $round = new StandingRoundInput($roundId, $minutesLimit, true, []);
        $standingRules = new StandingRules();
        $field = [];

        foreach ($results as $entryId => $result) {
            if ($result->didNotStart === false && $result->isNone() === false) {
                $field[$entryId] = StandingCalculator::scoreOf($standingRules, $round, new StandingEntryInput($entryId, $result, null, null, ''));
            }
        }

        $scores = array_values($field);
        $hundredths = $mode->valueFormat($params) === LeagueValueFormat::BasisPoints ? 1 : 100;
        $points = [];

        foreach ($field as $entryId => $score) {
            $value = $mode->weekValue($score, $scores, $params) ?? 0;
            // One event's worth - with whatever the strategy adds for taking part
            $total = $mode->total(new LeagueTotalContext([$value], 1, 1, 1, 1), $params);
            $points[$entryId] = new RankingPointFacts($total * $hundredths, LeagueField::place($score, $scores), count($scores), $score->result?->seconds === null);
        }

        return $points;
    }
}
