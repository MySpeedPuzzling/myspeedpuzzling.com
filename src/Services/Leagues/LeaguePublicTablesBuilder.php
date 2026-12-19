<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeaguePointsTable;
use SpeedPuzzling\Web\Results\League\LeaguePublicTables;
use SpeedPuzzling\Web\Results\League\LeaguePublicTableState;
use SpeedPuzzling\Web\Results\League\LeaguePublicWeek;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The public league table part (leagues PUB): a public LeagueView with its rules - each chosen strategy's explain()
 * with its validated params (LeagueRulesResolver: an unknown key reads as the family default, never a 500) - and per
 * division what the grid shows beyond the computed table (LeaguePublicTableState): its season's weeks with their days,
 * the gaps to the leader, the next night, the weeks played but not published yet, the chips and the plain words of
 * "How scoring works", and why a team has no place. Every rule-dependent line comes from the strategies, never from a
 * strategy key (J20). "Now" is the clock's: the guest cache lives 60 s, so a night that just started shows by then.
 */
readonly final class LeaguePublicTablesBuilder
{
    public function __construct(
        private LeagueRulesResolver $leagueRulesResolver,
        private ClockInterface $clock,
    ) {
    }

    public function build(LeagueView $view): LeaguePublicTables
    {
        $resolved = $this->leagueRulesResolver->resolve($view->rules, array_map(static fn (LeagueDivisionInput $division): string => $division->id, $view->divisions));
        $explain = static fn (LeagueResolvedRule $rule): TranslatableMessage => $rule->rule->explain($rule->params);

        $awardRules = [];

        foreach ($resolved->awards as $award) {
            $awardRules[$award->rule->key()] = $explain($award);
        }

        $now = $this->clock->now();
        $states = [];

        foreach ($view->result->tables as $table) {
            $states[] = self::state($view, $table, $resolved, $now);
        }

        // The overall table (moving-divisions.md Part 3): its own count rule, every night of the league
        $overall = $view->result->overall;

        return new LeaguePublicTables(
            view: $view,
            sidesRule: $view->result->groupTables !== [] ? $explain($resolved->sides) : null,
            awardRules: $awardRules,
            states: $states,
            pointsTable: LeaguePointsTable::of($resolved, $view->divisions),
            overallState: $overall !== null ? self::state($view, $overall->table, $resolved->forOverall(), $now, overall: true) : null,
        );
    }

    /**
     * @param bool $overall the table across the divisions: its values come from each division's own scoring, so its
     *     chips and "How scoring works" say each division's when they differ
     */
    private static function state(LeagueView $view, LeagueTable $table, LeagueResolvedRules $resolved, DateTimeImmutable $now, bool $overall = false): LeaguePublicTableState
    {
        $divisionId = $table->divisionId;
        $season = array_flip($table->seasonWeekIds);
        $counted = array_flip($table->countedWeekIds);
        $weeks = [];
        $playedNotCounted = [];
        $nextNight = null;

        foreach ($view->weeks as $week) {
            $nights = array_values(array_filter($week->rounds, static fn (LeagueViewRound $round): bool => self::forDivision($round, $divisionId)));

            foreach ($nights as $night) {
                // A night whose day is not known yet is to come until the last day of its week (RoundDay)
                if ($night->latestStartsAt() > $now && ($nextNight === null || $night->startsAt < $nextNight->startsAt)) {
                    $nextNight = $night;
                }
            }

            if (!isset($season[$week->id])) {
                continue;
            }

            // Played (a regular night of it has started) but not counted: its results are not all published yet - dated by
            // that night (a night may fall on any day of its week)
            $started = array_values(array_filter($nights, static fn (LeagueViewRound $round): bool => $round->makeUp === false && $round->latestStartsAt() <= $now));
            $isCounted = isset($counted[$week->id]);
            $publicWeek = new LeaguePublicWeek(
                $week->id,
                $week->position,
                $week->label,
                self::day($week, $nights),
                $isCounted,
                $isCounted === false && $started !== [] ? self::localDay($started[0]) : null,
                $started === [] || $started[0]->dayKnown,
            );
            $weeks[] = $publicWeek;

            if ($publicWeek->playedOn !== null) {
                $playedNotCounted[] = $publicWeek;
            }
        }

        // The division's own scoring params (moving-divisions.md Part 2) - one mode for the league
        $scoring = $resolved->scoringFor($divisionId);
        $lowerIsBetter = $scoring->rule->lowerIsBetter($scoring->params);
        $leader = null;
        $behind = [];
        $ranks = [];

        foreach ($table->rows as $row) {
            if ($row->rank === null || $row->total === null) {
                continue;
            }

            $ranks[] = $row->rank;
            $leader ??= $row->total;
            $gap = $lowerIsBetter ? $row->total - $leader : $leader - $row->total;

            if ($gap > 0) {
                $behind[$row->entrantId] = $gap;
            }
        }

        $count = $resolved->count;
        $required = $count->rule->required($table->weeksCounted, $table->weeksCounting, $count->params);
        $needed = max(
            $count->rule->minWeeksToRank($count->params),
            $scoring->rule->ranksOnlyComplete($scoring->params) ? $required : 1,
        );

        $scoringRule = $scoring->rule->explain($scoring->params);
        $scoringRules = [$scoringRule];

        if ($overall && $resolved->scoresPerDivision()) {
            $divisionNames = [];

            foreach ($view->divisions as $division) {
                $divisionNames[$division->id] = $division->name;
            }

            $scoringRule = new TranslatableMessage('league_public.overall.chip_own_points');
            $scoringRules = LeagueRulesInWords::scoring($resolved, $divisionNames);
        }

        $missedWeek = LeagueRulesInWords::missedWeek($resolved, $table->weeksCounting, $view->category);

        return new LeaguePublicTableState(
            weeks: $weeks,
            behind: $behind,
            behindSign: $lowerIsBetter ? '+' : '−',
            nextNight: $nextNight !== null ? $nextNight->startsAt->setTimezone(new DateTimeZone($nextNight->timezone)) : null,
            nextNightTimeKnown: $nextNight !== null && $nextNight->startTimeKnown,
            nextNightDayKnown: $nextNight === null || $nextNight->dayKnown,
            playedNotCounted: $playedNotCounted,
            chips: [
                $scoringRule,
                $count->rule->summary($count->params, $table->weeksCounting),
                $missedWeek[0],
                // The "–*" cells come from it (README "Who played") - only when the league does not count such a night
                ...(LeagueRulesInWords::substitute($resolved) !== [] ? [new TranslatableMessage('league_public.chip.substitute_not_counted')] : []),
            ],
            describe: $count->rule->describe($count->params, $table->weeksCounting),
            rules: [
                ...$overall ? LeagueRulesInWords::overall($resolved) : [],
                ...$scoringRules,
                ...$missedWeek,
                ...LeagueRulesInWords::substitute($resolved),
                ...array_map(static fn (LeagueResolvedRule $rule): TranslatableMessage => $rule->rule->explain($rule->params), $resolved->tieBreaks),
            ],
            noPlace: new TranslatableMessage('league_public.key.no_place', ['%count%' => max(1, $needed)]),
            sharedPlaces: count($ranks) !== count(array_unique($ranks)),
        );
    }

    private static function forDivision(LeagueViewRound $round, null|string $divisionId): bool
    {
        if ($divisionId === null || $round->divisionIds === []) {
            return true;
        }

        return in_array($divisionId, $round->divisionIds, true) || in_array(null, $round->divisionIds, true);
    }

    /**
     * @param list<LeagueViewRound> $nights
     */
    private static function day(LeagueViewWeek $week, array $nights): null|DateTimeImmutable
    {
        // A day at midnight UTC - the template formats it with timezone 'UTC', so it never shifts a day
        if ($week->startsOn !== null) {
            return new DateTimeImmutable($week->startsOn->format('Y-m-d'), new DateTimeZone('UTC'));
        }

        foreach ($nights as $night) {
            if ($night->makeUp === false) {
                return self::localDay($night);
            }
        }

        return null;
    }

    /**
     * The night's local day at midnight UTC (formatted with timezone 'UTC').
     */
    private static function localDay(LeagueViewRound $night): DateTimeImmutable
    {
        $local = $night->startsAt->setTimezone(new DateTimeZone($night->timezone));

        return new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));
    }
}
