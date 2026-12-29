<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Value\RoundCategory;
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
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeaguePointsByPlace;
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
        $pointsTable = LeaguePointsTable::of($resolved, $view->divisions);

        foreach ($view->result->tables as $table) {
            $states[] = self::state($view, $table, $resolved, $now, pointsTable: $pointsTable);
        }

        // The overall table (moving-divisions.md Part 3): its own count rule, every night of the league
        $overall = $view->result->overall;

        return new LeaguePublicTables(
            view: $view,
            sidesRule: $view->result->groupTables !== [] ? $explain($resolved->sides) : null,
            awardRules: $awardRules,
            states: $states,
            pointsTable: $pointsTable,
            overallState: $overall !== null ? self::state($view, $overall->table, $resolved->forOverall(), $now, overall: true, pointsTable: $pointsTable) : null,
        );
    }

    /**
     * Several nights make the week, or results of one are out already and it still does not count (a night the viewer is
     * not told about, of an event that is not public yet, holds it): "the results of the night" would be wrong.
     *
     * @param list<LeagueViewRound> $nights
     * @param list<LeagueViewRound> $started
     */
    private static function waitsForOtherNights(array $nights, array $started): bool
    {
        $regular = array_filter($nights, static fn (LeagueViewRound $round): bool => $round->makeUp === false);
        $different = array_unique(array_map(static fn (LeagueViewRound $round): string => $round->sideId . '|' . self::localDay($round)->format('Y-m-d'), $regular));

        return count($different) > 1 || array_any($started, static fn (LeagueViewRound $round): bool => $round->published);
    }

    /**
     * @param bool $overall the table across the divisions: its values come from each division's own scoring, so its
     *     chips and "How scoring works" say each division's when they differ
     * @param null|LeaguePointsTable $pointsTable the points by place per division, shown in "How scoring works": the
     *     chip then says only the division's first and last number, and the bullets do not repeat the numbers
     */
    private static function state(LeagueView $view, LeagueTable $table, LeagueResolvedRules $resolved, DateTimeImmutable $now, bool $overall = false, null|LeaguePointsTable $pointsTable = null): LeaguePublicTableState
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
                self::waitsForOtherNights($nights, $started),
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
        $rankOfTotal = [];
        $tieBroken = false;

        foreach ($table->rows as $row) {
            if ($row->rank === null || $row->total === null) {
                continue;
            }

            $ranks[] = $row->rank;
            $rankOfTotal[$row->total] ??= $row->rank;
            $tieBroken = $tieBroken || $rankOfTotal[$row->total] !== $row->rank;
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
        $divisionNames = [];

        foreach ($view->divisions as $division) {
            $divisionNames[$division->id] = $division->name;
        }

        // The place among all divisions brings the points (moving-divisions.md Part 7): the short line above the table says it
        // too, or somebody first in their division wonders about the points of a later place
        $wholeRound = $resolved->scoresWholeRound() && count($divisionNames) >= 2;
        $wholeRoundChip = [];
        $scoringRules = $wholeRound ? LeagueRulesInWords::scoring($resolved, $divisionNames) : [$scoringRule];

        if ($overall && $resolved->scoresPerDivision()) {
            $scoringRule = new TranslatableMessage('league_public.overall.chip_own_points');
            $scoringRules = LeagueRulesInWords::scoring($resolved, $divisionNames);
        }

        // The points table says every number (moving-divisions.md Part 2): a short chip "Points 29 → 14" and one bullet
        // pointing at the table instead of the same numbers again (2026-12-19)
        if ($pointsTable !== null) {
            foreach ($pointsTable->rows as $pointsRow) {
                if ($divisionId !== null && $pointsRow['divisionId'] === $divisionId) {
                    $scoringRule = self::pointsRange($pointsRow['points'], $pointsRow['later']) ?? $scoringRule;
                }
            }

            $scoringRules = [new TranslatableMessage('league_public.how.points_in_table'), ...self::pointsForPlaying($pointsTable, $divisionId)];
        } elseif ($scoring->rule instanceof LeaguePointsByPlace) {
            // One list for everybody: the same short chip, "How scoring works" says every number
            $points = $scoring->rule->pointsByPlace($scoring->params);
            $scoringRule = self::pointsRange($points['points'], $points['later'], $wholeRound) ?? $scoringRule;
        } elseif ($wholeRound) {
            $wholeRoundChip = [new TranslatableMessage('league_manage.rules.division_scoring.whole')];
        }

        $countSummary = $count->rule->summary($count->params, $table->weeksCounting);
        $missedWeek = LeagueRulesInWords::missedWeek($resolved, $table->weeksCounting, $view->category);
        // A counted week with a night not recorded yet (the organiser's preview): its teams' results may still come
        $waiting = array_any($table->rows, static fn (LeagueRow $row): bool => array_any($row->cells, static fn (LeagueWeekCell $cell): bool => $cell->status === LeagueCellStatus::Waiting));
        $allCounted = $table->weeksCounting > 0 && $table->weeksCounted >= $table->weeksCounting && $nextNight === null && $playedNotCounted === [] && $waiting === false;
        // The overall's own minimum is a chip; "How scoring works" says it once - in the overall's own sentence when there
        // is one, else as every table's "It takes … to be ranked"
        $ownMinimum = $overall && $resolved->overall !== null ? $resolved->overall->rule->minWeeks($resolved->overall->params) : null;
        $missedWeekRules = $ownMinimum !== null && $resolved->scoresPerDivision() === false
            ? array_values(array_filter($missedWeek, static fn (TranslatableMessage $line): bool => $line->getMessage() !== LeagueRulesInWords::MIN_WEEKS))
            : $missedWeek;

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
                ...$wholeRoundChip,
                $countSummary,
                ...$ownMinimum !== null && $ownMinimum > 1 ? [new TranslatableMessage('league_public.chip.min_weeks', ['%count%' => $ownMinimum])] : [],
                $missedWeek[0],
                // The "–*" cells come from it (README "Who played") - only when the league does not count such a night
                ...(LeagueRulesInWords::substitute($resolved) !== [] ? [new TranslatableMessage('league_public.chip.substitute_not_counted')] : []),
            ],
            describe: $count->rule->describe($count->params, $table->weeksCounting),
            rules: [
                ...$overall ? self::overallInWords($resolved, $table, $view->category) : [],
                ...$scoringRules,
                ...$missedWeekRules,
                ...LeagueRulesInWords::substitute($resolved),
                ...array_map(static fn (LeagueResolvedRule $rule): TranslatableMessage => $rule->rule->explain($rule->params), $resolved->tieBreaks),
            ],
            noPlace: $allCounted
                ? self::missedTheMinimum($table, $needed, $count->rule->minWeeksToRank($count->params), !$overall && $resolved->divisionsFromEvent() && !$resolved->divisionTables->showsEveryDivision())
                : new TranslatableMessage('league_public.key.no_place', ['%count%' => max(1, $needed)]),
            sharedPlaces: count($ranks) !== count(array_unique($ranks)),
            usualDivision: $overall && $view->result->overall !== null ? $view->result->overall->usualDivisions($view->teams) : [],
            tieBroken: $tieBroken,
            allCounted: $allCounted,
            countSummary: $countSummary,
        );
    }

    /**
     * Why a team has no place once everything is counted (2026-12-19) - no "yet", no "so far". The number is the one the
     * rows bear out: a team without a place played fewer, a team with one at least that many (a missed week scored by
     * the rules, or a division with fewer dates, makes "all that count" the wrong number) - else no number is said.
     *
     * @param int $needed the weeks that count and the minimum, the bigger one
     * @param bool $here a division's table of the weeks played in it (divisions from the event): the team may have
     *     played enough elsewhere
     */
    private static function missedTheMinimum(LeagueTable $table, int $needed, int $minimum, bool $here): TranslatableMessage
    {
        foreach ([$needed, $minimum] as $weeks) {
            $weeks = max(1, $weeks);

            if (array_all($table->rows, static fn (LeagueRow $row): bool => $row->rank === null ? $row->played < $weeks : $row->played >= $weeks)) {
                return new TranslatableMessage($here ? 'league_public.unplaced.fewer_here' : 'league_public.unplaced.fewer', ['%count%' => $weeks]);
            }
        }

        return new TranslatableMessage('league_public.unplaced.not_enough');
    }

    /**
     * "Points 50 → 11": what the first place and the last ones get, never a list of twenty numbers. With the place in the
     * whole round it says so in the same breath.
     *
     * @param list<int> $points
     */
    private static function pointsRange(array $points, int $later, bool $wholeRound = false): null|TranslatableMessage
    {
        return $points === [] ? null : new TranslatableMessage($wholeRound ? 'league_public.chip.points_range_whole' : 'league_public.chip.points_range', ['%first%' => $points[0], '%last%' => $later > 0 ? $later : $points[array_key_last($points)]]);
    }

    /**
     * The overall table in words: with points of each division's own, what a week brings ("each week counts the points
     * earned in the division played in that week") and how many count, from the league's own rules (2026-12-19);
     * otherwise the overall rule's explain().
     *
     * @return list<TranslatableMessage>
     */
    private static function overallInWords(LeagueResolvedRules $resolved, LeagueTable $table, RoundCategory $category): array
    {
        $lines = LeagueRulesInWords::overall($resolved);

        if ($lines === [] || $resolved->scoresPerDivision() === false || $resolved->overall === null) {
            return $lines;
        }

        $name = $resolved->overall->params['name'] ?? null;

        return [new TranslatableMessage('league_public.how.overall_points.' . $category->value, [
            '%name%' => is_string($name) && $name !== '' ? $name : new TranslatableMessage('league.rules.overall.all_results.default_name'),
            '%count_rule%' => $resolved->count->rule->explainSeason($resolved->count->params, $table->weeksCounting),
        ])];
    }

    /**
     * The points for playing at all, which the table of places does not show: the division's own - for the overall table
     * each division's, named, unless they are the same everywhere.
     *
     * @return list<TranslatableMessage>
     */
    private static function pointsForPlaying(LeaguePointsTable $pointsTable, null|string $divisionId): array
    {
        $rows = array_values(array_filter($pointsTable->rows, static fn (array $row): bool => $divisionId === null || $row['divisionId'] === $divisionId));
        $same = count(array_unique(array_column($rows, 'playing'))) === 1;
        $lines = [];

        foreach ($same ? array_slice($rows, 0, 1) : $rows as $row) {
            if ($row['playing'] === 0) {
                continue;
            }

            $line = new TranslatableMessage('league_public.how.points_for_playing', ['%points%' => $row['playing'], '%count%' => $row['playing']]);
            $lines[] = $same ? $line : new TranslatableMessage('league.rules.together.division_scoring', ['%division%' => $row['name'], '%rule%' => $line]);
        }

        return $lines;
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
