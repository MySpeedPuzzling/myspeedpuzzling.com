<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Query\GetLeaguesOfRounds;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * What a result that did not finish counts as in each league the round is a night of - the results desk's "counts as
 * 1:37:10 in the league" (docs/features/competitions-management/results-desk.md). Only for a league whose scoring mode
 * adds up times (its week value is the round score in seconds) and that adds time per missing piece, on a round with a
 * time limit: the round's limit + the penalty × the pieces missing.
 *
 * The numbers come from the league's own code, never re-implemented: StandingCalculator::scoreOf() and the mode's
 * weekValue() for one and two pieces missing - the week value is linear in the pieces missing, so the desk's script
 * computes `baseSeconds + secondsPerPiece × missing` for any count as it is typed (LeagueUnfinishedTimesTest pins that
 * the line equals scoreOf() for every count).
 */
readonly final class LeagueUnfinishedTimes
{
    public function __construct(
        private GetLeaguesOfRounds $getLeaguesOfRounds,
        private LeagueRulesResolver $leagueRulesResolver,
    ) {
    }

    /**
     * @return list<array{name: string, baseSeconds: int, secondsPerPiece: int}> by league name; empty for a round of no
     *     such league or without a time limit
     */
    public function forRound(string $roundId, null|int $minutesLimit): array
    {
        if ($minutesLimit === null || $minutesLimit < 1) {
            return [];
        }

        $lines = [];

        foreach ($this->getLeaguesOfRounds->rulesOfRound($roundId) as $league) {
            try {
                $rules = LeagueRules::fromArray($league['rules']);
            } catch (InvalidLeagueRules) {
                // A rules read never fails a page - the league's own pages warn about it
                continue;
            }

            $line = self::of($this->leagueRulesResolver->resolve($rules), $minutesLimit);

            if ($line !== null) {
                $lines[] = ['name' => $league['name'], ...$line];
            }
        }

        return $lines;
    }

    /**
     * A night of a league that also penalises pieces missing from a finished puzzle - the results desk shows the
     * finished time's "pieces missing" box there (results-desk.md "Didn't finish")
     */
    public function penalisesFinishedMissing(string $roundId): bool
    {
        foreach ($this->getLeaguesOfRounds->rulesOfRound($roundId) as $league) {
            try {
                $rules = LeagueRules::fromArray($league['rules']);
            } catch (InvalidLeagueRules) {
                continue;
            }

            if ($rules->penaliseFinishedMissing && $rules->penaltySecondsPerPiece > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return null|array{baseSeconds: int, secondsPerPiece: int} null = the league gives an unfinished result no time of
     *     its own (a mode that compares teams, no penalty per missing piece)
     */
    public static function of(LeagueResolvedRules $rules, int $minutesLimit): null|array
    {
        $mode = $rules->scoring;

        if ($mode->rule->comparesInField($mode->params) || $mode->rule->valueFormat($mode->params) !== LeagueValueFormat::Seconds) {
            return null;
        }

        $one = self::weekValue($rules, $minutesLimit, 1);
        $two = self::weekValue($rules, $minutesLimit, 2);

        if ($one === null || $two === null || $two <= $one) {
            return null;
        }

        return ['baseSeconds' => $one - ($two - $one), 'secondsPerPiece' => $two - $one];
    }

    /**
     * The week value of a result that did not finish with `$missing` pieces missing - as LeagueReader scores a cell
     */
    public static function weekValue(LeagueResolvedRules $rules, int $minutesLimit, int $missing, int $placed = 1): null|int
    {
        $score = StandingCalculator::scoreOf(
            $rules->roundRules,
            new StandingRoundInput('', $minutesLimit, true, []),
            new StandingEntryInput('', RoundEntryResult::unfinished($placed), null, $placed + $missing, ''),
        );

        return $rules->scoring->rule->weekValue($score, [], $rules->scoring->params);
    }
}
