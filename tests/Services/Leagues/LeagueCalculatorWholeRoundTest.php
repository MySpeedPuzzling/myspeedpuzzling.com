<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueOverall;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\AllResultsOverall;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * Points by the place in the whole round (docs/features/leagues/moving-divisions.md Part 7): the place among everybody
 * brings the points, each division keeps its own table. Everything around the place - ties, unfinished puzzles, who
 * counts, best N, the minimum - is the same as with the division's place. Made-up players; points 10, 8, 6, 4, 2.
 */
final class LeagueCalculatorWholeRoundTest extends TestCase
{
    use LeagueCalculatorTesting;

    public function testThePlaceInTheWholeRoundBringsThePointsOfEveryDivisionsTable(): void
    {
        $whole = self::compute(self::points(), self::evening());

        // Ana 40, Ben 42, Cora 45, Dan 50, Eva 55 minutes
        self::assertSame(['ana' => [1, 10], 'cora' => [2, 6], 'eva' => [3, 2]], self::ranks(self::table($whole, 'one')));
        self::assertSame(['ben' => [1, 8], 'dan' => [2, 4]], self::ranks(self::table($whole, 'two')));
        self::assertSame([], $whole->warnings);

        // The other answer to the same evening
        $division = self::compute(self::points(LeaguePointsFrom::Division), self::evening());
        self::assertSame(['ana' => [1, 10], 'cora' => [2, 8], 'eva' => [3, 6]], self::ranks(self::table($division, 'one')));
        self::assertSame(['ben' => [1, 10], 'dan' => [2, 8]], self::ranks(self::table($division, 'two')));

        // Points by how many were beaten count everybody of the round, too: five played
        $beaten = self::compute(self::points(mode: new PointsFieldSizeScoring()), self::evening());
        self::assertSame(['ben' => [1, 4], 'dan' => [2, 2]], self::ranks(self::table($beaten, 'two')));
    }

    public function testEqualTimesInTwoDivisionsShareThePlaceAndTheNextOneIsSkipped(): void
    {
        $result = self::compute(self::points(), self::season([
            self::done('w1', 'ana', 2400, division: 'one'),
            self::done('w1', 'ben', 2400, division: 'two'),
            self::done('w1', 'cora', 2700, division: 'one'),
        ], 1));

        self::assertSame(10, self::value($result->tables[0], 'ana'));
        self::assertSame(10, self::value($result->tables[1], 'ben'));
        self::assertSame(6, self::value($result->tables[0], 'cora'));
    }

    public function testAPuzzleNotFinishedIsPlacedAfterEverybodyWhoFinishedInTheWholeRound(): void
    {
        $result = self::compute(self::points(), self::season([
            self::unfinished('w1', 'ana', 400, division: 'one'),
            self::done('w1', 'cora', 5000, division: 'one'),
            self::done('w1', 'ben', 5300, division: 'two'),
            self::unfinished('w1', 'dan', 450, division: 'two'),
        ], 1));

        self::assertSame(10, self::value($result->tables[0], 'cora'));
        self::assertSame(8, self::value($result->tables[1], 'ben'));
        // More pieces placed first, whatever the division
        self::assertSame(6, self::value($result->tables[1], 'dan'));
        self::assertSame(4, self::value($result->tables[0], 'ana'));
    }

    public function testWhoCountsInNoDivisionTakesNoPlace(): void
    {
        // Fay is in no division of the league, Eva's night with a substitute does not count
        $input = self::season([
            self::done('w1', 'fay', 1000),
            self::done('w1', 'eva', 1200, division: 'one', substitute: true),
            self::done('w1', 'ana', 2400, division: 'one'),
            self::done('w1', 'ben', 2500, division: 'two'),
        ], 1, extra: [self::team('fay')]);
        $result = self::compute(self::points(countParams: ['substituteNights' => 'not_counted']), $input);

        self::assertSame(10, self::value($result->tables[0], 'ana'));
        self::assertSame(8, self::value($result->tables[1], 'ben'));
        self::assertSame(LeagueCellStatus::Missed, self::row($result->tables[0], 'eva')->cells['w1']->status);
    }

    public function testAPlayerWhoMovesKeepsThePointsOfThePlaceInTheWholeRound(): void
    {
        // Ben plays week 1 in two and week 2 in one; he is in one now
        $input = self::season([
            self::done('w1', 'ana', 2400, division: 'one'),
            self::done('w1', 'ben', 2500, division: 'two'),
            self::done('w1', 'dan', 2600, division: 'two'),
            self::done('w2', 'ben', 2300, division: 'one'),
            self::done('w2', 'dan', 2350, division: 'two'),
            self::done('w2', 'ana', 2400, division: 'one'),
        ], 2, divisionOf: ['ben' => 'one']);

        $all = self::compute(self::points(from: LeagueDivisionsFrom::Event, tables: LeagueDivisionTables::NowAll, overall: true), $input);
        self::assertSame(18, self::row(self::table($all, 'one'), 'ben')->total);
        self::assertSame('two', self::row(self::table($all, 'one'), 'ben')->cells['w1']->divisionId);
        self::assertSame(14, self::row(self::table($all, 'two'), 'dan')->total);
        // The table across the divisions adds up the same points
        self::assertInstanceOf(LeagueOverall::class, $all->overall);
        self::assertSame(['ben' => [1, 18], 'ana' => [2, 16], 'dan' => [3, 14]], array_slice(self::ranks($all->overall->table), 0, 3));

        $here = self::compute(self::points(from: LeagueDivisionsFrom::Event), $input);
        self::assertSame(10, self::row(self::table($here, 'one'), 'ben')->total);
        self::assertSame(LeagueCellStatus::PlayedElsewhere, self::row(self::table($here, 'one'), 'ben')->cells['w1']->status);
        self::assertSame(8, self::row(self::table($here, 'two'), 'ben')->total);
    }

    public function testATeamWithResultsInTwoDivisionsOfOneWeekTakesOnePlaceFromTheOthers(): void
    {
        $result = self::compute(self::points(from: LeagueDivisionsFrom::Event), self::season([
            self::done('w1', 'ben', 2300, round: 'a', division: 'one'),
            self::done('w1', 'ben', 2350, round: 'b', division: 'two'),
            self::done('w1', 'ana', 2400, division: 'one'),
        ], 1));

        self::assertSame(10, self::row(self::table($result, 'one'), 'ben')->cells['w1']->value);
        self::assertSame(8, self::row(self::table($result, 'one'), 'ana')->cells['w1']->value, 'second behind Ben, not third');
        self::assertSame([LeagueWarningKind::PlayedTwice], array_column($result->warnings, 'kind'));
    }

    public function testBestWeeksAndTheMinimumWorkOnThesePointsAsOnAnyOther(): void
    {
        $input = self::season([
            self::done('w1', 'ana', 2400, division: 'one'),
            self::done('w1', 'ben', 2300, division: 'two'),
            self::done('w2', 'ana', 2400, division: 'one'),
            self::done('w2', 'ben', 2500, division: 'two'),
            self::done('w2', 'dan', 2600, division: 'two'),
            self::done('w3', 'ana', 2400, division: 'one'),
            self::done('w3', 'ben', 2350, division: 'two'),
        ], 3);
        $result = self::compute(self::points(countParams: ['n' => 2, 'minWeeks' => 2]), $input);

        // Ana 8, 10, 8 - the best two; Ben 10, 8, 10; Dan played once of the two needed
        self::assertSame([1, 18], self::ranks($result->tables[0])['ana']);
        self::assertSame(['ben' => [1, 20], 'dan' => [null, 6]], self::ranks($result->tables[1]));
    }

    public function testDifferentPuzzlesOfTheDivisionsAreComparedPerPuzzle(): void
    {
        // As in the table of everybody: nobody is placed against another puzzle
        $result = self::compute(self::points(), self::season([
            self::done('w1', 'ana', 2400, puzzle: 'harbour', division: 'one'),
            self::done('w1', 'ben', 2300, puzzle: 'meadow', division: 'two'),
            self::done('w1', 'dan', 2500, puzzle: 'meadow', division: 'two'),
        ], 1));

        self::assertSame(10, self::value($result->tables[0], 'ana'));
        self::assertSame(10, self::value($result->tables[1], 'ben'));
        self::assertSame(8, self::value($result->tables[1], 'dan'));
    }

    /**
     * @param array<string, mixed> $countParams
     */
    private static function points(
        LeaguePointsFrom $pointsFrom = LeaguePointsFrom::WholeRound,
        PointsTableScoring|PointsFieldSizeScoring $mode = new PointsTableScoring(),
        array $countParams = [],
        LeagueDivisionsFrom $from = LeagueDivisionsFrom::Team,
        LeagueDivisionTables $tables = LeagueDivisionTables::PlayedHere,
        bool $overall = false,
    ): LeagueResolvedRules {
        $rules = self::rules($mode, $mode instanceof PointsTableScoring ? ['table' => [10, 8, 6, 4, 2]] : [], $countParams);
        $overallRule = new AllResultsOverall();

        return new LeagueResolvedRules(
            scoring: $rules->scoring,
            count: $rules->count,
            missedWeek: $rules->missedWeek,
            tieBreaks: [],
            sides: $rules->sides,
            awards: [],
            roundRules: $rules->roundRules,
            divisionsFrom: $from,
            divisionTables: $tables,
            overall: $overall ? new LeagueResolvedRule($overallRule, $overallRule->validate([])) : null,
            pointsFrom: $pointsFrom,
        );
    }

    private static function evening(): LeagueInput
    {
        return self::season([
            self::done('w1', 'ana', 2400, 'harbour', division: 'one'),
            self::done('w1', 'cora', 2700, 'harbour', division: 'one'),
            self::done('w1', 'eva', 3300, 'harbour', division: 'one'),
            self::done('w1', 'ben', 2520, 'harbour', division: 'two'),
            self::done('w1', 'dan', 3000, 'harbour', division: 'two'),
        ], 1);
    }

    /**
     * @param list<LeagueRoundCell> $cells
     * @param array<string, string> $divisionOf team => its division now, when another than usual
     * @param list<LeagueEntrantInput> $extra
     */
    private static function season(array $cells, int $weeks, array $divisionOf = [], array $extra = []): LeagueInput
    {
        $teams = $extra;

        foreach (['ana' => 'one', 'cora' => 'one', 'eva' => 'one', 'ben' => 'two', 'dan' => 'two'] as $team => $division) {
            if (in_array($team, array_map(static fn (LeagueRoundCell $cell): string => $cell->entrantId, $cells), true)) {
                $teams[] = self::team($team, $divisionOf[$team] ?? $division);
            }
        }

        return self::input(self::weeks($weeks), $teams, $cells, ['one', 'two']);
    }

    private static function value(LeagueTable $table, string $team): null|int
    {
        return self::row($table, $team)->cells['w1']->value;
    }
}
