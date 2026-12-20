<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\NotCountedMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\SumTopEqualSides;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * Builders for the calculator's unit tests - made-up teams, weeks named w1..wN, rounds named freely. Round scores go
 * through StandingCalculator::scoreOf() like the reader's, so the league never re-implements them.
 */
trait LeagueCalculatorTesting
{
    /**
     * @param array<string, mixed> $scoringParams
     * @param array<string, mixed> $countParams
     * @param array<string, mixed> $missedParams
     * @param list<array{LeagueTieBreak, array<string, mixed>}> $tieBreaks
     * @param array<string, mixed> $sidesParams
     * @param list<array{LeagueAward, array<string, mixed>}> $awards
     */
    private static function rules(
        LeagueScoringMode $scoring = new TotalTimeScoring(),
        array $scoringParams = [],
        array $countParams = [],
        LeagueMissedWeekRule $missedWeek = new NotCountedMissedWeek(),
        array $missedParams = [],
        array $tieBreaks = [],
        LeagueSideRule $sides = new SumTopEqualSides(),
        array $sidesParams = [],
        array $awards = [],
        int $penalty = 0,
        StandingOrder $order = StandingOrder::FinishedRoundsFirst,
    ): LeagueResolvedRules {
        $count = new BestNCountPolicy();

        return new LeagueResolvedRules(
            scoring: new LeagueResolvedRule($scoring, $scoring->validate($scoringParams)),
            count: new LeagueResolvedRule($count, $count->validate($countParams)),
            missedWeek: new LeagueResolvedRule($missedWeek, $missedWeek->validate($missedParams)),
            tieBreaks: array_map(static fn (array $pair): LeagueResolvedRule => new LeagueResolvedRule($pair[0], $pair[0]->validate($pair[1])), $tieBreaks),
            sides: new LeagueResolvedRule($sides, $sides->validate($sidesParams)),
            awards: array_map(static fn (array $pair): LeagueResolvedRule => new LeagueResolvedRule($pair[0], $pair[0]->validate($pair[1])), $awards),
            roundRules: (new LeagueRules(penaltySecondsPerPiece: $penalty, order: $order))->standingRules(),
        );
    }

    /**
     * Weeks w1..w{$weeks}; the first `$counted` count now (all of them by default).
     *
     * @return list<LeagueWeekInput>
     */
    private static function weeks(int $weeks, null|int $counted = null): array
    {
        return array_map(
            static fn (int $number): LeagueWeekInput => new LeagueWeekInput('w' . $number, $number, null, true, $number <= ($counted ?? $weeks)),
            range(1, $weeks),
        );
    }

    /**
     * @param list<LeagueWeekInput> $weeks
     * @param array<string, LeagueEntrantInput>|list<LeagueEntrantInput> $entrants
     * @param list<LeagueRoundCell> $cells
     * @param list<string> $divisions
     * @param list<string> $groups
     * @param array<string, LeagueWeekLimit> $limits
     */
    private static function input(array $weeks, array $entrants, array $cells, array $divisions = [], array $groups = [], array $limits = []): LeagueInput
    {
        $byId = [];

        foreach ($entrants as $entrant) {
            $byId[$entrant->id] = $entrant;
        }

        return new LeagueInput(
            weeks: $weeks,
            divisions: array_map(static fn (string $id): LeagueDivisionInput => new LeagueDivisionInput($id, ucfirst($id)), $divisions),
            groups: array_map(static fn (string $id): LeagueGroupInput => new LeagueGroupInput($id, ucfirst($id)), $groups),
            entrants: $byId,
            cells: $cells,
            limitsByWeekDivision: $limits,
        );
    }

    private static function team(string $id, null|string $division = null, null|string $side = null, bool $hidden = false): LeagueEntrantInput
    {
        return new LeagueEntrantInput($id, ucfirst($id), $division, $side, $hidden);
    }

    /**
     * A finished cell.
     */
    private static function done(string $week, string $team, int $seconds, null|string $puzzle = null, null|string $round = null, null|string $division = null, bool $makeUp = false, bool $substitute = false, null|int $pieces = null, null|int $expected = null, bool $oneMissing = false): LeagueRoundCell
    {
        return self::cell($week, $team, RoundEntryResult::finished($seconds), 90, $puzzle, $round, $division, $makeUp, $substitute, $pieces ?? 500, $expected, oneMissing: $oneMissing);
    }

    /**
     * An unfinished cell: `$placed` of `$pieces` when the round's `$limit` minutes ran out (null = no limit).
     */
    private static function unfinished(string $week, string $team, int $placed, null|int $limit = 90, int $pieces = 500, int $penalty = 0, null|string $puzzle = null, null|string $round = null, null|string $division = null): LeagueRoundCell
    {
        return self::cell($week, $team, RoundEntryResult::unfinished($placed), $limit, $puzzle, $round, $division, false, false, $pieces, null, $penalty);
    }

    private static function cell(string $week, string $team, RoundEntryResult $result, null|int $limit, null|string $puzzle, null|string $round, null|string $division, bool $makeUp, bool $substitute, int $pieces, null|int $expected, int $penalty = 0, bool $oneMissing = false): LeagueRoundCell
    {
        $roundId = $round ?? $week . ($makeUp ? '-make-up' : '-night');
        $roundInput = new StandingRoundInput($roundId, $limit, true, []);
        $entry = new StandingEntryInput('t:' . $team . $roundId, $result, null, $pieces, $team);
        $score = StandingCalculator::scoreOf((new LeagueRules(penaltySecondsPerPiece: $penalty))->standingRules(), $roundInput, $entry);

        return new LeagueRoundCell($week, $roundId, $division, $team, $score, $makeUp, $substitute, $pieces, $expected, $puzzle, 'team:' . $team . '-' . $roundId, oneMissing: $oneMissing);
    }

    private static function table(LeagueResult $result, null|string $division = null): LeagueTable
    {
        foreach ($result->tables as $table) {
            if ($table->divisionId === $division) {
                return $table;
            }
        }

        self::fail('No table for ' . ($division ?? 'the league'));
    }

    /**
     * @return array<string, array{null|int, null|int}> team => [rank, total] in table order
     */
    private static function ranks(LeagueTable $table): array
    {
        $ranks = [];

        foreach ($table->rows as $row) {
            $ranks[$row->entrantId] = [$row->rank, $row->total];
        }

        return $ranks;
    }

    private static function row(LeagueTable $table, string $team): LeagueRow
    {
        foreach ($table->rows as $row) {
            if ($row->entrantId === $team) {
                return $row;
            }
        }

        self::fail('No row for ' . $team);
    }

    private static function compute(LeagueResolvedRules $rules, LeagueInput $input): LeagueResult
    {
        return LeagueCalculator::compute($rules, $input);
    }

    private static function score(int $seconds): StandingRoundScore
    {
        return new StandingRoundScore('r', \SpeedPuzzling\Web\Value\StandingScoreStatus::Finished, RoundEntryResult::finished($seconds), $seconds, timeSeconds: $seconds);
    }
}
