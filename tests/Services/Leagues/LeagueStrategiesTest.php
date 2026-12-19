<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Services\Leagues\Rules\Award\BestSingleWeekAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\Award\MostImprovedAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\Award\PerfectAttendanceAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\Award\VsExpectedAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\FixedPenaltyMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\TimeLimitMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\WorstOfWeekMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\AverageTimeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PercentOfBestScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PercentOfMedianScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\AvgTopKSides;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\PointsSumSides;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\WeeksWonSides;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\CountbackTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\LatestWeekTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\MedianTimeTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\MostWeekWinsTieBreak;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * A worked example per built-in strategy (J20: each strategy = one class + translations + a test), computed by hand,
 * through LeagueCalculator::compute() so each one is seen as the league uses it. Made-up teams.
 */
final class LeagueStrategiesTest extends TestCase
{
    use LeagueCalculatorTesting;

    public function testAverageTime(): void
    {
        $input = self::input(self::weeks(3), [self::team('aster'), self::team('birch')], [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 3300), self::done('w3', 'aster', 3601),
            self::done('w1', 'birch', 3200), self::done('w2', 'birch', 3200), self::done('w3', 'birch', 3500),
        ]);

        // aster (3000 + 3300 + 3601) / 3 = 3300.33 → 3300; birch 9900 / 3 = 3300 → shared
        self::assertSame(['aster' => [1, 3300], 'birch' => [1, 3300]], self::ranks(self::table(self::compute(self::rules(scoring: new AverageTimeScoring()), $input))));
        // Best 2 of 3: aster (3000 + 3300) / 2 = 3150, birch 3200
        self::assertSame(['aster' => [1, 3150], 'birch' => [2, 3200]], self::ranks(self::table(self::compute(self::rules(scoring: new AverageTimeScoring(), countParams: ['n' => 2]), $input))));
    }

    public function testPointsByFieldSizeComparesTeamsOnTheSamePuzzleUnderRotation(): void
    {
        $teams = [self::team('aster'), self::team('birch'), self::team('cedar')];
        $cells = [
            self::done('w1', 'aster', 3000, 'p1'), self::done('w1', 'birch', 3300, 'p2'), self::done('w1', 'cedar', 3500, 'p1'),
            self::done('w2', 'aster', 3100, 'p2'), self::done('w2', 'birch', 3200, 'p1'), self::done('w2', 'cedar', 3400, 'p2'),
        ];
        $result = self::compute(self::rules(scoring: new PointsFieldSizeScoring()), self::input(self::weeks(2), $teams, $cells));

        // p1 field = aster 3000, birch 3200, cedar 3500 → 3, 2, 1; p2 field = aster 3100, birch 3300, cedar 3400 → 3, 2, 1
        self::assertSame(['aster' => [1, 6], 'birch' => [2, 4], 'cedar' => [3, 2]], self::ranks(self::table($result)));
        self::assertSame(LeagueValueFormat::Points, self::table($result)->format);
        self::assertSame([], $result->warnings);

        // One week-2 cell without its puzzle: week 2 falls back to the week field (aster 3100, birch 3200, cedar → 3, 2,
        // 1) with a warning; week 1 keeps its same-puzzle fields - p1 = aster 3000, cedar 3500 + birch's named week-2
        // 3200 → aster 3, cedar 1; p2 = birch 3300 + aster's week-2 3100 → birch 1
        $cells[5] = self::done('w2', 'cedar', 3400);
        $fallback = self::compute(self::rules(scoring: new PointsFieldSizeScoring()), self::input(self::weeks(2), $teams, $cells));
        self::assertSame(['aster' => [1, 6], 'birch' => [2, 3], 'cedar' => [3, 2]], self::ranks(self::table($fallback)));
        self::assertEquals([new LeagueWarning(LeagueWarningKind::DifferentPuzzles, weekId: 'w2')], $fallback->warnings);

        // Participation points: + 5 per week played
        $participation = self::compute(self::rules(scoring: new PointsFieldSizeScoring(), scoringParams: ['participationPoints' => 5]), self::input(self::weeks(2), $teams, $cells));
        self::assertSame(16, self::row(self::table($participation), 'aster')->total);
    }

    public function testPointsTableAndAMissedWeekWorthNothing(): void
    {
        $input = self::input(self::weeks(2), [self::team('aster'), self::team('birch'), self::team('cedar')], [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3000), self::done('w1', 'cedar', 3500),
            self::done('w2', 'aster', 3100), self::done('w2', 'cedar', 3000),
        ]);
        $result = self::compute(self::rules(scoring: new PointsTableScoring()), $input);

        // Week 1: aster and birch share 1st (25 each), cedar 3rd (15); week 2: cedar 25, aster 18, birch missed = 0
        self::assertSame(['aster' => [1, 43], 'cedar' => [2, 40], 'birch' => [3, 25]], self::ranks(self::table($result)));
        self::assertSame(0, self::row(self::table($result), 'birch')->cells['w2']->value);
        self::assertSame(LeagueCellStatus::Missed, self::row(self::table($result), 'birch')->cells['w2']->status);

        $custom = self::compute(self::rules(scoring: new PointsTableScoring(), scoringParams: ['table' => [3, 1]]), $input);
        // Week 1: 3, 3, 0 (past the table); week 2: cedar 3, aster 1
        self::assertSame(['aster' => [1, 4], 'birch' => [2, 3], 'cedar' => [2, 3]], self::ranks(self::table($custom)));
    }

    public function testPointsTablePlacesAfterTheTableGetTheLastNumberAgain(): void
    {
        $input = self::input(self::weeks(1), [self::team('aster'), self::team('birch'), self::team('cedar'), self::team('dahlia')], [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3100), self::done('w1', 'cedar', 3200), self::done('w1', 'dahlia', 3300),
        ]);
        $mode = new PointsTableScoring();
        $last = $mode->validate(['table' => [5, 3], 'afterTable' => PointsTableScoring::AFTER_TABLE_LAST]);
        $result = self::compute(self::rules(scoring: $mode, scoringParams: $last), $input);

        // 5, 3, then every later place 3 again
        self::assertSame(['aster' => [1, 5], 'birch' => [2, 3], 'cedar' => [2, 3], 'dahlia' => [2, 3]], self::ranks(self::table($result)));
        self::assertSame(['points' => [5, 3], 'later' => 3], $mode->pointsByPlace($last));
        self::assertSame('league.rules.scoring.points_table.explain_last', $mode->explain($last)->getMessage());
        self::assertSame(['%table%' => '5, 3', '%last%' => 3], $mode->explain($last)->getParameters());

        // The default stays as it always was: 0 past the table, and the sentence without "every later place"
        $zero = $mode->validate(['table' => [5, 3]]);
        // Stored only when `last`: absent = 0, so a league that never chose keeps its stored params (and API answers)
        self::assertSame(['table' => [5, 3], 'participationPoints' => 0], $zero);
        self::assertSame($zero, $mode->validate(['table' => [5, 3], 'afterTable' => PointsTableScoring::AFTER_TABLE_ZERO]));
        self::assertSame(0, self::row(self::table(self::compute(self::rules(scoring: $mode, scoringParams: $zero), $input)), 'dahlia')->cells['w1']->value);
        self::assertSame(['points' => [5, 3], 'later' => 0], $mode->pointsByPlace($zero));
        self::assertSame('league.rules.scoring.points_table.explain', $mode->explain($zero)->getMessage());
        self::assertSame('league.rules.scoring.points_table.explain_participation_last', $mode->explain(['participationPoints' => 2] + $last)->getMessage());
    }

    public function testPercentOfTheBestAndOfTheMedian(): void
    {
        $input = self::input(self::weeks(2), [self::team('aster'), self::team('birch'), self::team('cedar')], [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3600), self::done('w1', 'cedar', 4200),
            self::done('w2', 'aster', 4000), self::done('w2', 'birch', 3200), self::unfinished('w2', 'cedar', 400),
        ]);

        // Best: week 1 = 10000, 8333, 7143; week 2 (best 3200) = 8000, 10000, unfinished 0 → ÷ 2 weeks
        $best = self::table(self::compute(self::rules(scoring: new PercentOfBestScoring()), $input));
        self::assertSame(['birch' => [1, 9167], 'aster' => [2, 9000], 'cedar' => [3, 3572]], self::ranks($best));
        self::assertSame(LeagueValueFormat::BasisPoints, $best->format);

        // Median: week 1 median 3600 → 12000, 10000, 8571; week 2 median of the finished (3200, 4000) = 3600 → 9000, 11250, 0
        $median = self::table(self::compute(self::rules(scoring: new PercentOfMedianScoring()), $input));
        self::assertSame(['birch' => [1, 10625], 'aster' => [2, 10500], 'cedar' => [3, 4286]], self::ranks($median));
    }

    public function testMissedWeekRules(): void
    {
        $input = self::input(self::weeks(2), [self::team('aster'), self::team('birch')], [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3400),
            self::done('w2', 'aster', 3100),
        ], limits: ['w2|' => new LeagueWeekLimit(90, 1000, 5)]);
        $birch = static fn (LeagueResult $result): array => [self::row(self::table($result), 'birch')->cells['w2']->value, self::row(self::table($result), 'birch')->total];

        // The worst of the week (aster's 3100 is the only one) + 60 s
        self::assertSame([3160, 6560], $birch(self::compute(self::rules(missedWeek: new WorstOfWeekMissedWeek(), missedParams: ['extraSeconds' => 60]), $input)));
        // The time limit + 5 s × 1000 pieces
        self::assertSame([10400, 13800], $birch(self::compute(self::rules(missedWeek: new TimeLimitMissedWeek()), $input)));
        // A fixed 2 hours
        self::assertSame([7200, 10600], $birch(self::compute(self::rules(missedWeek: new FixedPenaltyMissedWeek()), $input)));
        self::assertSame(LeagueCellStatus::MissedScored, self::row(self::table(self::compute(self::rules(missedWeek: new FixedPenaltyMissedWeek()), $input)), 'birch')->cells['w2']->status);

        // No limit in that week: nothing to score - the week is missing
        $noLimit = self::input(self::weeks(2), [self::team('aster'), self::team('birch')], $input->cells);
        self::assertSame([null, 3400], $birch(self::compute(self::rules(missedWeek: new TimeLimitMissedWeek()), $noLimit)));
    }

    public function testTieBreaksMostWeekWinsAndLatestWeek(): void
    {
        $input = self::input(self::weeks(3), [self::team('aster'), self::team('birch'), self::team('cedar')], [
            // Totals: aster 9000, birch 9000, cedar 9600
            self::done('w1', 'aster', 2900), self::done('w2', 'aster', 3050), self::done('w3', 'aster', 3050),
            self::done('w1', 'birch', 3100), self::done('w2', 'birch', 3000), self::done('w3', 'birch', 2900),
            self::done('w1', 'cedar', 3200), self::done('w2', 'cedar', 3200), self::done('w3', 'cedar', 3200),
        ]);

        // Wins: aster week 1, birch weeks 2 and 3 → birch first
        self::assertSame(['birch' => [1, 9000], 'aster' => [2, 9000], 'cedar' => [3, 9600]], self::ranks(self::table(self::compute(self::rules(tieBreaks: [[new MostWeekWinsTieBreak(), []]]), $input))));
        // The latest week: birch's 2900 beats aster's 3050
        self::assertSame(['birch' => [1, 9000], 'aster' => [2, 9000], 'cedar' => [3, 9600]], self::ranks(self::table(self::compute(self::rules(tieBreaks: [[new LatestWeekTieBreak(), []]]), $input))));
    }

    public function testCountbackComparesTheWeeksOneByOneFromTheBest(): void
    {
        $countback = new CountbackTieBreak();
        $points = new LeagueTieBreakContext(weekIds: [], rows: [], lowerIsBetter: false);
        $times = new LeagueTieBreakContext(weekIds: [], rows: [], lowerIsBetter: true);

        // The club's example (both 272 in their championship): two weeks of 39 beat one - the second place decides
        $two39s = self::valuesRow('aster', [25, 39, 37, 29, 39, 35, 31, 37]);
        $one39 = self::valuesRow('birch', [39, 37, 37, 35, 35, 29, 27, 25, 19, 13, 13]);
        self::assertLessThan(0, $countback->compare($two39s, $one39, $points, []));
        self::assertGreaterThan(0, $countback->compare($one39, $two39s, $points, []));

        // Everything equal while both have weeks: more valued weeks goes first; the very same list = no decision
        self::assertGreaterThan(0, $countback->compare(self::valuesRow('aster', [39, 37]), self::valuesRow('birch', [37, 39, 0]), $points, []));
        self::assertSame(0, $countback->compare(self::valuesRow('aster', [39, 37]), self::valuesRow('birch', [37, 39]), $points, []));
        // A week without a value is not one of them
        self::assertSame(0, $countback->compare(self::valuesRow('aster', [39, null]), self::valuesRow('birch', [39]), $points, []));
        // A missed week's value is no placement: 3, 3 + a missed 0 against 3, 3, 0 played - the played 0 is the longer list
        self::assertGreaterThan(0, $countback->compare(self::valuesRow('aster', [3, 3], missed: [0]), self::valuesRow('birch', [3, 3, 0]), $points, []));
        // ... and a missed 0 never beats a team with fewer played weeks: 3 + a missed 0 against 3 = no decision
        self::assertSame(0, $countback->compare(self::valuesRow('aster', [3], missed: [0]), self::valuesRow('birch', [3]), $points, []));
        // A missed penalty time in a time mode is not in the list either
        self::assertGreaterThan(0, $countback->compare(self::valuesRow('aster', [3000], missed: [3600]), self::valuesRow('birch', [3000, 3600]), $times, []));

        // Time modes: lower is better
        self::assertLessThan(0, $countback->compare(self::valuesRow('aster', [3100, 3000]), self::valuesRow('birch', [3000, 3150]), $times, []));
    }

    public function testCountbackSplitsEqualPointsByTheMostBestPlaces(): void
    {
        $input = self::input(self::weeks(3), [self::team('aster'), self::team('birch'), self::team('cedar')], [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3100), self::done('w1', 'cedar', 3200),
            self::done('w2', 'aster', 3000), self::done('w2', 'birch', 3100), self::done('w2', 'cedar', 3200),
            self::done('w3', 'birch', 3000), self::done('w3', 'cedar', 3100), self::done('w3', 'aster', 3200),
        ]);
        $rules = static fn (array $tieBreaks): array => self::ranks(self::table(self::compute(self::rules(scoring: new PointsTableScoring(), scoringParams: ['table' => [3, 2, 1]], tieBreaks: $tieBreaks), $input)));

        // aster 3 + 3 + 1 = 7, birch 2 + 2 + 3 = 7: shared without a tie-break
        self::assertSame(['aster' => [1, 7], 'birch' => [1, 7], 'cedar' => [3, 4]], $rules([]));
        // Countback: 3, 3, 1 beats 3, 2, 2
        self::assertSame(['aster' => [1, 7], 'birch' => [2, 7], 'cedar' => [3, 4]], $rules([[new CountbackTieBreak(), []]]));
        // The latest week alone says the other way round - the list's order decides which one is asked first
        self::assertSame(['birch' => [1, 7], 'aster' => [2, 7], 'cedar' => [3, 4]], $rules([[new LatestWeekTieBreak(), []], [new CountbackTieBreak(), []]]));
    }

    public function testMedianTimeOfTheFinishedResults(): void
    {
        $median = new MedianTimeTieBreak();
        $context = new LeagueTieBreakContext(weekIds: [], rows: [], lowerIsBetter: false, finishedTimes: [
            'aster' => [3000, 2000, 4000],
            'birch' => [2900, 3200, 3100, 2800],
            'cedar' => [],
        ]);

        // Twice the median: odd count = the middle one, even = the two middle ones added up
        self::assertSame(6000, MedianTimeTieBreak::doubleMedian([3000, 2000, 4000]));
        self::assertSame(6000, MedianTimeTieBreak::doubleMedian([2900, 3200, 3100, 2800]));
        self::assertSame(6001, MedianTimeTieBreak::doubleMedian([3001, 3000]));
        self::assertNull(MedianTimeTieBreak::doubleMedian([]));

        $row = static fn (string $id): LeagueRow => self::valuesRow($id, []);
        // 3000 against (2900 + 3100) / 2 = 3000: no decision; a team without any time goes after (also one not listed)
        self::assertSame(0, $median->compare($row('aster'), $row('birch'), $context, []));
        self::assertLessThan(0, $median->compare($row('aster'), $row('cedar'), $context, []));
        self::assertGreaterThan(0, $median->compare($row('dune'), $row('birch'), $context, []));
        self::assertSame(0, $median->compare($row('cedar'), $row('dune'), $context, []));
    }

    public function testMedianTimeSplitsEqualPointsAndLeavesUnfinishedAndMissedWeeksOut(): void
    {
        $teams = [self::team('aster'), self::team('birch'), self::team('cedar'), self::team('dune')];
        $input = self::input(self::weeks(3), $teams, [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3100), self::done('w1', 'cedar', 3200), self::done('w1', 'dune', 3300),
            self::done('w2', 'birch', 2000), self::done('w2', 'aster', 2200), self::done('w2', 'cedar', 3200), self::done('w2', 'dune', 3300),
            // aster misses week 3, birch does not finish it
            self::done('w3', 'dune', 3000), self::done('w3', 'cedar', 3100), self::unfinished('w3', 'birch', 400),
        ]);
        $rules = static fn (array $tieBreaks): array => self::ranks(self::table(self::compute(self::rules(scoring: new PointsTableScoring(), scoringParams: ['table' => [3, 2]], tieBreaks: $tieBreaks), $input)));

        // Points 3, 2, later 0: aster 3 + 2 + 0 (missed), birch 2 + 3 + 0 (3rd) = 5 each
        self::assertSame(['aster' => [1, 5], 'birch' => [1, 5], 'dune' => [3, 3], 'cedar' => [4, 2]], $rules([]));
        // Medians: aster (3000 + 2200) / 2 = 2600, birch (3100 + 2000) / 2 = 2550 - the unfinished week left out (its
        // 90-minute limit would have made birch's 3100)
        self::assertSame(['birch' => [1, 5], 'aster' => [2, 5], 'dune' => [3, 3], 'cedar' => [4, 2]], $rules([[new MedianTimeTieBreak(), []]]));
    }

    public function testSideRules(): void
    {
        $teams = [
            self::team('aster', null, 'east'), self::team('birch', null, 'east'), self::team('cedar', null, 'east'),
            self::team('dune', null, 'west'), self::team('elm', null, 'west'),
        ];
        $input = self::input(self::weeks(2), $teams, [
            self::done('w1', 'aster', 3000), self::done('w1', 'birch', 3200), self::done('w1', 'cedar', 3400), self::done('w1', 'dune', 3100), self::done('w1', 'elm', 3300),
            self::done('w2', 'aster', 3500), self::done('w2', 'birch', 3100), self::done('w2', 'cedar', 3300), self::done('w2', 'dune', 2900), self::done('w2', 'elm', 3700),
        ], groups: ['east', 'west']);
        $sides = static fn (LeagueResult $result): array => array_map(static fn (LeagueGroupRow $row): array => [$row->groupId, $row->rank, $row->total], $result->groupTables[0]->rows);

        // Mean of the 2 best per week: week 1 east (3000 + 3200) / 2 = 3100, west (3100 + 3300) / 2 = 3200;
        // week 2 east (3100 + 3300) / 2 = 3200, west (2900 + 3700) / 2 = 3300 → east 6300, west 6500
        $avg = self::compute(self::rules(sides: new AvgTopKSides(), sidesParams: ['k' => 2]), $input);
        self::assertSame([['east', 1, 6300], ['west', 2, 6500]], $sides($avg));
        self::assertSame(['w1' => 3100, 'w2' => 3200], $avg->groupTables[0]->rows[0]->weeks);
        self::assertSame(LeagueValueFormat::Seconds, $avg->groupTables[0]->format);
        // K = 3: west has only 2 teams - no week score, no season score
        self::assertSame([['east', null, null], ['west', null, null]], $sides(self::compute(self::rules(sides: new AvgTopKSides(), sidesParams: ['k' => 3]), $input)));

        // Weeks won with K = 1: week 1 east (3000), week 2 west (2900) → 1 : 1, shared
        $won = self::compute(self::rules(sides: new WeeksWonSides(), sidesParams: ['k' => 1]), $input);
        self::assertSame([['east', 1, 1], ['west', 1, 1]], $sides($won));
        self::assertSame(LeagueValueFormat::Count, $won->groupTables[0]->format);

        // Points sum: every ranked team's total - east 6500 + 6300 + 6700 = 19500, west 6000 + 7000 = 13000 (time: lower wins)
        self::assertSame([['west', 1, 13000], ['east', 2, 19500]], $sides(self::compute(self::rules(sides: new PointsSumSides()), $input)));
        // ... K = 1: east 6300 (birch), west 6000 (dune)
        self::assertSame([['west', 1, 6000], ['east', 2, 6300]], $sides(self::compute(self::rules(sides: new PointsSumSides(), sidesParams: ['k' => 1]), $input)));
    }

    public function testAwardLines(): void
    {
        $teams = [self::team('aster'), self::team('birch'), self::team('cedar', hidden: true), self::team('dune')];
        $input = self::input(self::weeks(3), $teams, [
            // 1000 pieces: aster 2000 s → 30.00 ppm, then 1500 s → 40.00 ppm
            self::done('w1', 'aster', 2000, pieces: 1000, expected: 3000),
            self::done('w2', 'aster', 2400, pieces: 1000, expected: 2400),
            self::done('w3', 'aster', 1500, pieces: 1000),
            self::done('w1', 'birch', 2500, pieces: 1000, expected: 2500),
            self::done('w2', 'birch', 2000, pieces: 1000, expected: 3000),
            self::done('w3', 'birch', 2400, pieces: 1000),
            // cedar is hidden from this viewer: never on a line
            self::done('w1', 'cedar', 1000, pieces: 1000, expected: 3000),
            self::done('w2', 'cedar', 1000, pieces: 1000),
            self::done('w3', 'cedar', 900, pieces: 1000),
            self::done('w1', 'dune', 3000, pieces: 1000),
        ]);
        $result = self::compute(self::rules(awards: [
            [new VsExpectedAward(), []],
            [new MostImprovedAward(), []],
            [new BestSingleWeekAward(), ['top' => 2]],
            [new PerfectAttendanceAward(), []],
        ]), $input);
        $lines = [];

        foreach ($result->awards as $line) {
            $lines[$line->key] = array_map(static fn (LeagueAwardEntry $entry): array => [$entry->entrantId, $entry->value], $line->entries);
        }

        // vs expected: aster (15000 + 10000) / 2 = 12500; birch (10000 + 15000) / 2 = 12500 → table order
        self::assertSame([['aster', 12500], ['birch', 12500]], $lines['vs_expected']);
        // most improved: aster 3000 → 4000 = +1000; birch 2400 → 2500 = +100
        self::assertSame([['aster', 1000], ['birch', 100]], $lines['most_improved']);
        // best single week, top 2: aster 1500, birch 2000 (cedar 900 hidden, the next moves up)
        self::assertSame([['aster', 1500], ['birch', 2000]], $lines['best_single_week']);
        self::assertSame([['aster', 3], ['birch', 3]], $lines['perfect_attendance']);
        self::assertSame(
            [LeagueValueFormat::BasisPoints, LeagueValueFormat::Hundredths, LeagueValueFormat::Seconds, LeagueValueFormat::Count],
            array_map(static fn (LeagueAwardLine $line): LeagueValueFormat => $line->format, $result->awards),
        );
    }

    /**
     * A row whose played weeks hold these values (null = a week without one), then missed weeks valued by the rule.
     *
     * @param list<null|int> $values
     * @param list<int> $missed
     */
    private static function valuesRow(string $team, array $values, array $missed = []): LeagueRow
    {
        $cells = [];

        foreach ($values as $index => $value) {
            $cells['w' . ($index + 1)] = new LeagueWeekCell($value === null ? LeagueCellStatus::Missed : LeagueCellStatus::Scored, $value, roundId: $value === null ? null : 'r' . $index);
        }

        foreach ($missed as $index => $value) {
            $cells['w' . (count($values) + $index + 1)] = new LeagueWeekCell(LeagueCellStatus::MissedScored, $value);
        }

        return new LeagueRow($team, null, true, null, count($values), count($values), $cells);
    }
}
