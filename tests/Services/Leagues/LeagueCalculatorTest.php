<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\TimeLimitMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\BestWeekTieBreak;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * LeagueCalculator (docs/features/leagues/README.md "Scoring", plan §3.2) on hand-computed tables. The organiser's shape
 * with made-up names: one event, a Monday and a Tuesday night feeding ONE table, two sides (East 3 teams, West 2), a
 * rotation of five 500-piece puzzles (each team a different one per week), a make-up, a missed week, a 90-minute limit +
 * 10 s per piece not placed, best 4 of 5 dropped at the end.
 */
final class LeagueCalculatorTest extends TestCase
{
    use LeagueCalculatorTesting;

    private const string COMPETITIVE = 'competitive';

    public function testTheOrganisersShapeAtTheEndOfTheSeason(): void
    {
        $result = self::compute(self::seasonRules(), self::season(5));
        $table = self::table($result, self::COMPETITIVE);

        // By hand - best 4 of 5, at the end:
        // dune: 2800 2850 2950 2700 2750 → the 2950 dropped → 11100
        // aster: 3000 3100 [3200 make-up of week 3] 2900 3050 → the 3200 dropped → 12050
        // birch: 3300 [unfinished 450/500 = 5400 + 50 × 10 = 5900] 3250 3150 3200 → finished first, the 5900 dropped → 12900
        // cedar: 3500 3400 (missed) 3450 3600 → its four count → 13950
        // elm: 3600 3700 3650 (missed) (missed) → 3 of 4 → listed after, unranked, 10950 so far
        self::assertSame([
            'dune' => [1, 11100],
            'aster' => [2, 12050],
            'birch' => [3, 12900],
            'cedar' => [4, 13950],
            'elm' => [null, 10950],
        ], self::ranks($table));
        self::assertFalse($table->provisional);
        self::assertSame([5, 5], [$table->weeksCounted, $table->weeksCounting]);
        self::assertSame(LeagueValueFormat::Seconds, $table->format);

        $aster = self::row($table, 'aster');
        self::assertSame(LeagueCellStatus::Dropped, $aster->cells['w3']->status);
        self::assertSame(3200, $aster->cells['w3']->value);
        self::assertSame('w3', $aster->cells['w3']->makeUpForWeekId, 'the make-up counts for week 3');
        self::assertSame('p3', $aster->cells['w3']->puzzleId);
        self::assertSame([5, 4], [$aster->played, $aster->kept]);

        $birch = self::row($table, 'birch');
        self::assertSame(5900, $birch->cells['w2']->value, 'the 90-minute limit + 10 s per piece not placed (J13)');
        self::assertTrue($birch->cells['w2']->dropped);
        self::assertTrue($birch->cells['w4']->playedTwice, 'Monday and Tuesday in one week');
        self::assertSame(3150, $birch->cells['w4']->value, 'the best of the week');

        $cedar = self::row($table, 'cedar');
        self::assertSame(LeagueCellStatus::Missed, $cedar->cells['w3']->status);
        self::assertNull($cedar->cells['w3']->value);

        $elm = self::row($table, 'elm');
        self::assertFalse($elm->complete);
        self::assertSame(3, $elm->played);

        // Sides: East has 3 ranked teams, West 1 (elm is not ranked) → K = 1: East 12050 (aster), West 11100 (dune)
        self::assertCount(1, $result->groupTables);
        $sides = $result->groupTables[0];
        self::assertSame(1, $sides->k);
        self::assertSame([['west', 1, 11100], ['east', 2, 12050]], array_map(static fn (LeagueGroupRow $row): array => [$row->groupId, $row->rank, $row->total], $sides->rows));
        self::assertSame(['west' => ['dune'], 'east' => ['aster', 'birch', 'cedar']], $sides->topBySide);
        self::assertSame(LeagueValueFormat::Seconds, $sides->format);

        self::assertEquals(
            [new LeagueWarning(LeagueWarningKind::PlayedTwice, weekId: 'w4', entrantId: 'birch')],
            $result->warnings,
        );
    }

    public function testMidSeasonAtTheEndSumsEverythingAndListsAMissedWeekAfter(): void
    {
        $table = self::table(self::compute(self::seasonRules(), self::season(3)), self::COMPETITIVE);

        // 3 of 5 weeks counted: nothing dropped yet; cedar missed week 3 → "2 of 3", listed after
        self::assertSame([
            'dune' => [1, 8600],
            'aster' => [2, 9300],
            'elm' => [3, 10950],
            'birch' => [4, 12450],
            'cedar' => [null, 6900],
        ], self::ranks($table));
        self::assertTrue($table->provisional);
        self::assertSame(LeagueCellStatus::NotCounted, self::row($table, 'dune')->cells['w4']->status);
    }

    public function testEveryWeekKeepsTheSameNumberForEveryTeamMidSeason(): void
    {
        $rules = self::seasonRules(dropTiming: 'every_week');
        $table = self::table(self::compute($rules, self::season(3)), self::COMPETITIVE);

        // required = max(1, 3 − (5 − 4)) = 2: every team keeps its best two
        self::assertSame([
            'dune' => [1, 5650],
            'aster' => [2, 6100],
            'birch' => [3, 6550],
            'cedar' => [4, 6900],
            'elm' => [5, 7250],
        ], self::ranks($table));
        self::assertTrue(self::row($table, 'aster')->cells['w3']->dropped);
    }

    public function testAMissedWeekScoresTheTimeLimitWhenTheLeagueSaysSo(): void
    {
        $rules = self::seasonRules(missedWeek: new TimeLimitMissedWeek());
        $limits = [];

        foreach (['w1', 'w2', 'w3', 'w4', 'w5'] as $week) {
            $limits[LeagueInput::weekDivisionKey($week, self::COMPETITIVE)] = new LeagueWeekLimit(90, 500, 10);
        }

        $season = self::season(5);
        $table = self::table(self::compute($rules, new LeagueInput($season->weeks, $season->divisions, $season->groups, $season->entrants, $season->cells, $limits)), self::COMPETITIVE);

        // A missed week = 5400 + 500 × 10 = 10400, never finished: elm's two missed weeks fill its 4 of 5, cedar's one is dropped
        self::assertSame(10400, self::row($table, 'elm')->cells['w4']->value);
        self::assertSame(LeagueCellStatus::MissedScored, self::row($table, 'elm')->cells['w4']->status);
        self::assertSame(LeagueCellStatus::Dropped, self::row($table, 'cedar')->cells['w3']->status);
        // elm: 3600 + 3700 + 3650 + 10400 (one missed week dropped) = 21350
        self::assertSame([
            'dune' => [1, 11100],
            'aster' => [2, 12050],
            'birch' => [3, 12900],
            'cedar' => [4, 13950],
            'elm' => [5, 21350],
        ], self::ranks($table));
    }

    public function testAMakeUpOnTheSameNightAsARegularRoundIsTwoWeeksNotPlayedTwice(): void
    {
        // The reader put the make-up into week 1 (its puzzle) - the regular round of that night stays in week 2
        $result = self::compute(self::rules(), self::input(self::weeks(2), [self::team('aster')], [
            self::done('w2', 'aster', 3000, 'p2', round: 'night-2'),
            self::done('w1', 'aster', 3300, 'p1', round: 'make-up-night-2', makeUp: true),
        ]));

        $row = self::row(self::table($result), 'aster');
        self::assertSame([1, 6300], [$row->rank, $row->total]);
        self::assertFalse($row->cells['w1']->playedTwice);
        self::assertSame([], $result->warnings);
    }

    public function testTiesShareThePlaceUnlessATieBreakSeparatesThem(): void
    {
        $cells = [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 3200),
            self::done('w1', 'birch', 3100), self::done('w2', 'birch', 3100),
            self::done('w1', 'cedar', 3300), self::done('w2', 'cedar', 3300),
        ];
        $input = self::input(self::weeks(2), [self::team('aster'), self::team('birch'), self::team('cedar')], $cells);

        self::assertSame(['aster' => [1, 6200], 'birch' => [1, 6200], 'cedar' => [3, 6600]], self::ranks(self::table(self::compute(self::rules(), $input))));

        // Best single week: aster's 3000 beats birch's 3100
        $broken = self::compute(self::rules(tieBreaks: [[new BestWeekTieBreak(), []]]), $input);
        self::assertSame(['aster' => [1, 6200], 'birch' => [2, 6200], 'cedar' => [3, 6600]], self::ranks(self::table($broken)));
    }

    public function testSubstituteOnlyWhenTheCellSaysSoAndHiddenTeamsStayRanked(): void
    {
        $result = self::compute(self::rules(), self::input(self::weeks(1), [self::team('aster', hidden: true), self::team('birch')], [
            self::done('w1', 'aster', 3000, substitute: true),
            self::done('w1', 'birch', 3100),
        ]));
        $table = self::table($result);

        self::assertTrue(self::row($table, 'aster')->cells['w1']->withSubstitute);
        self::assertFalse(self::row($table, 'birch')->cells['w1']->withSubstitute);
        // Hidden from this viewer: still first - the reader drops the row after ranking, birch stays second
        self::assertSame(['aster' => [1, 3000], 'birch' => [2, 3100]], self::ranks($table));
    }

    public function testANightWithASubstituteCountsByDefaultAndIsAMissedWeekWhenTheLeagueSaysSo(): void
    {
        $cells = [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 2900, substitute: true),
            self::done('w1', 'birch', 3100), self::done('w2', 'birch', 3200, oneMissing: true),
        ];
        $input = self::input(self::weeks(2), [self::team('aster'), self::team('birch')], $cells);

        // Counts (the default): the substitute night is a week like any other, marked
        $counted = self::table(self::compute(self::rules(), $input));
        self::assertSame(['aster' => [1, 5900], 'birch' => [2, 6300]], self::ranks($counted));
        self::assertSame(LeagueCellStatus::Scored, self::row($counted, 'aster')->cells['w2']->status);
        self::assertTrue(self::row($counted, 'aster')->cells['w2']->withSubstitute);

        // Does not count: as if aster missed week 2 - the missed-week rule applies (not counted: no time that week)
        $rules = self::rules(countParams: ['substituteNights' => 'not_counted']);
        $notCounted = self::table(self::compute($rules, $input));
        $cell = self::row($notCounted, 'aster')->cells['w2'];
        self::assertSame(LeagueCellStatus::Missed, $cell->status);
        self::assertNull($cell->value);
        self::assertTrue($cell->withSubstitute, 'the week says why it is missed');
        // One was missing always counts, with its own mark
        $birch = self::row($notCounted, 'birch')->cells['w2'];
        self::assertSame([LeagueCellStatus::Scored, 3200, true, false], [$birch->status, $birch->value, $birch->oneMissing, $birch->withSubstitute]);
        self::assertSame(3000, self::row($notCounted, 'aster')->total);
        self::assertSame(6300, self::row($notCounted, 'birch')->total);

        // With the time limit for a missed week, the substitute night scores like a missed one
        $limits = [];
        foreach (['w1', 'w2'] as $week) {
            $limits[LeagueInput::weekDivisionKey($week, null)] = new LeagueWeekLimit(90, 500, 10);
        }
        $scored = self::table(self::compute(
            self::rules(missedWeek: new TimeLimitMissedWeek(), countParams: ['substituteNights' => 'not_counted']),
            self::input(self::weeks(2), [self::team('aster'), self::team('birch')], $cells, limits: $limits),
        ));
        self::assertSame([LeagueCellStatus::MissedScored, 10400, true], [self::row($scored, 'aster')->cells['w2']->status, self::row($scored, 'aster')->cells['w2']->value, self::row($scored, 'aster')->cells['w2']->withSubstitute]);

        // Points by field size: the night left out is no team beaten either - birch alone in week 2's field (1 point)
        $points = self::table(self::compute(self::rules(scoring: new PointsFieldSizeScoring(), countParams: ['substituteNights' => 'not_counted']), $input));
        self::assertSame(1, self::row($points, 'birch')->cells['w2']->value);
        self::assertSame(LeagueCellStatus::Missed, self::row($points, 'aster')->cells['w2']->status);
    }

    public function testDivisionsHaveTheirOwnTablesAndSidesOnlyWhereTeamsHaveThem(): void
    {
        $result = self::compute(self::rules(), self::input(self::weeks(1), [
            self::team('aster', 'competitive', 'east'),
            self::team('birch', 'competitive', 'west'),
            self::team('fern', 'relaxed'),
        ], [
            self::done('w1', 'aster', 3000, division: 'competitive'),
            self::done('w1', 'birch', 3100, division: 'competitive'),
            self::done('w1', 'fern', 5000, division: 'relaxed'),
            // An entry of fern in a Competitive round never moves into the Relaxed table
            self::done('w1', 'fern', 2000, division: 'competitive'),
        ], ['competitive', 'relaxed'], ['east', 'west']));

        self::assertSame(['aster' => [1, 3000], 'birch' => [2, 3100]], self::ranks(self::table($result, 'competitive')));
        self::assertSame(['fern' => [1, 5000]], self::ranks(self::table($result, 'relaxed')));
        self::assertCount(1, $result->groupTables);
        self::assertSame('competitive', $result->groupTables[0]->divisionId);
    }

    public function testTheHolidayShapeOneEventWeeksTimesDivisions(): void
    {
        // One event, 5 weeks × 2 divisions, best 4 of 5 at the end; birch misses week 2, fern plays only 3 weeks
        $teams = [self::team('aster', 'fast'), self::team('birch', 'fast'), self::team('fern', 'easy'), self::team('gorse', 'easy')];
        $cells = [];

        foreach ([1 => [3000, 3200, 5000, 5100], 2 => [3100, null, 5200, 4900], 3 => [2900, 3000, null, 5000], 4 => [3050, 3100, 4800, 5300], 5 => [3300, 2950, null, 5050]] as $week => [$aster, $birch, $fern, $gorse]) {
            foreach (['aster' => [$aster, 'fast'], 'birch' => [$birch, 'fast'], 'fern' => [$fern, 'easy'], 'gorse' => [$gorse, 'easy']] as $team => [$seconds, $division]) {
                if ($seconds !== null) {
                    $cells[] = self::done('w' . $week, $team, $seconds, division: $division);
                }
            }
        }

        $result = self::compute(self::rules(countParams: ['n' => 4]), self::input(self::weeks(5), $teams, $cells, ['fast', 'easy']));

        // aster drops 3300 → 3000 + 3100 + 2900 + 3050 = 12050; birch keeps its 4 → 3200 + 3000 + 3100 + 2950 = 12250
        self::assertSame(['aster' => [1, 12050], 'birch' => [2, 12250]], self::ranks(self::table($result, 'fast')));
        // gorse drops 5300 → 5100 + 4900 + 5000 + 5050 = 20050; fern 3 of 4 → unranked, 15000
        self::assertSame(['gorse' => [1, 20050], 'fern' => [null, 15000]], self::ranks(self::table($result, 'easy')));
    }

    public function testADivisionSkippingAWeekStillGetsItsDropAtTheEnd(): void
    {
        // 6 weeks, best 4 at the end; week 6 runs for `fast` only (easy has its regular rounds in weeks 1-5)
        $teams = [self::team('aster', 'fast'), self::team('fern', 'easy')];
        $cells = [];

        foreach ([1 => [3000, 5000], 2 => [3100, 5200], 3 => [2900, 4800], 4 => [3050, 5300], 5 => [3300, 5050], 6 => [3200, null]] as $week => [$aster, $fern]) {
            $cells[] = self::done('w' . $week, 'aster', $aster, division: 'fast');

            if ($fern !== null) {
                $cells[] = self::done('w' . $week, 'fern', $fern, division: 'easy');
            }
        }

        $base = self::input(self::weeks(6), $teams, $cells, ['fast', 'easy']);
        $input = new LeagueInput($base->weeks, $base->divisions, $base->groups, $base->entrants, $base->cells, countedByWeekDivision: [
            LeagueInput::weekDivisionKey('w6', 'easy') => false,
        ], outsideSeasonByWeekDivision: [LeagueInput::weekDivisionKey('w6', 'easy') => true]);
        $result = self::compute(self::rules(countParams: ['n' => 4]), $input);

        // easy: M = 5, all counted → complete, the 5300 dropped → 5000 + 5200 + 4800 + 5050 = 20050
        $easy = self::table($result, 'easy');
        self::assertSame([5, 5], [$easy->weeksCounted, $easy->weeksCounting]);
        self::assertFalse($easy->provisional);
        self::assertSame(['fern' => [1, 20050]], self::ranks($easy));
        self::assertTrue(self::row($easy, 'fern')->cells['w4']->dropped);
        // fast: M = 6, the two slowest dropped → 3000 + 3100 + 2900 + 3050 = 12050
        self::assertSame(['aster' => [1, 12050]], self::ranks(self::table($result, 'fast')));
    }

    public function testATeamWhoseNightIsNotRecordedYetWaitsInsteadOfMissing(): void
    {
        // Week 2 counts (Monday recorded), Tuesday still waits: dune plays Tuesdays - waiting, not missed
        $base = self::input(self::weeks(2), [self::team('aster'), self::team('dune')], [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 3100),
            self::done('w1', 'dune', 2900),
        ]);
        $waiting = new LeagueInput($base->weeks, $base->divisions, $base->groups, $base->entrants, $base->cells, waitingByWeekDivision: [LeagueInput::weekDivisionKey('w2', null) => true]);

        $table = self::table(self::compute(self::rules(countParams: ['n' => 2]), $waiting));
        $dune = self::row($table, 'dune');
        self::assertSame(LeagueCellStatus::Waiting, $dune->cells['w2']->status);
        self::assertNull($dune->cells['w2']->value);
        // Its sum so far, listed after the complete ones (a 1-week sum never beats a 2-week one)
        self::assertSame(['aster' => [1, 6100], 'dune' => [null, 2900]], self::ranks($table));

        // Without the waiting mark the same week is missed - and under the time-limit rule it would score 90 minutes
        $missed = self::table(self::compute(self::rules(countParams: ['n' => 2]), $base));
        self::assertSame(LeagueCellStatus::Missed, self::row($missed, 'dune')->cells['w2']->status);
        $limits = [LeagueInput::weekDivisionKey('w2', null) => new LeagueWeekLimit(90, 500, 10)];
        $rules = self::rules(countParams: ['n' => 2], missedWeek: new TimeLimitMissedWeek());
        self::assertSame(LeagueCellStatus::MissedScored, self::row(self::table(self::compute($rules, new LeagueInput($base->weeks, $base->divisions, $base->groups, $base->entrants, $base->cells, $limits))), 'dune')->cells['w2']->status);
        self::assertSame(LeagueCellStatus::Waiting, self::row(self::table(self::compute($rules, new LeagueInput($base->weeks, $base->divisions, $base->groups, $base->entrants, $base->cells, $limits, waitingByWeekDivision: [LeagueInput::weekDivisionKey('w2', null) => true]))), 'dune')->cells['w2']->status);
    }

    public function testASideWithoutARankedTeamHasNoSideScore(): void
    {
        // west's only team played 1 of 2 weeks: unranked, so K = 0 and neither side has a score
        $result = self::compute(self::rules(), self::input(self::weeks(2), [self::team('aster', null, 'east'), self::team('dune', null, 'west')], [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 3100),
            self::done('w1', 'dune', 2900),
        ], groups: ['east', 'west']));

        self::assertSame([[null, null], [null, null]], array_map(static fn ($row): array => [$row->rank, $row->total], $result->groupTables[0]->rows));
    }

    public function testAnUnfinishedResultWithoutALimitHasNoTimeButRanksByPiecesInAPointsMode(): void
    {
        $cells = [
            self::done('w1', 'aster', 3000),
            self::unfinished('w1', 'birch', 400, limit: null),
            self::unfinished('w1', 'cedar', 300, limit: null),
        ];
        $input = self::input(self::weeks(1), [self::team('aster'), self::team('birch'), self::team('cedar')], $cells);

        $time = self::compute(self::rules(), $input);
        self::assertSame(LeagueCellStatus::UnfinishedWithoutLimit, self::row(self::table($time), 'birch')->cells['w1']->status);
        self::assertSame(['aster' => [1, 3000], 'birch' => [null, null], 'cedar' => [null, null]], self::ranks(self::table($time)));
        self::assertContainsEquals(new LeagueWarning(LeagueWarningKind::UnfinishedWithoutLimit, weekId: 'w1', entrantId: 'birch', roundId: 'w1-night'), $time->warnings);

        // Field of 3: finished first, then by pieces placed → 3, 2, 1 points
        $points = self::compute(self::rules(scoring: new PointsFieldSizeScoring()), $input);
        self::assertSame(['aster' => [1, 3], 'birch' => [2, 2], 'cedar' => [3, 1]], self::ranks(self::table($points)));
    }

    public function testMinimumWeeksToBeRanked(): void
    {
        $input = self::input(self::weeks(3), [self::team('aster'), self::team('birch')], [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 3000), self::done('w3', 'aster', 3000),
            self::done('w1', 'birch', 2000),
        ]);

        $table = self::table(self::compute(self::rules(scoring: new PointsFieldSizeScoring(), countParams: ['minWeeks' => 2]), $input));
        // Points rank everyone who played - but birch played one week of the two needed
        self::assertSame(['aster' => [1, 3], 'birch' => [null, 2]], self::ranks($table));
    }

    private static function seasonRules(string $dropTiming = 'at_end', null|\SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule $missedWeek = null): \SpeedPuzzling\Web\Results\League\LeagueResolvedRules
    {
        return $missedWeek === null
            ? self::rules(countParams: ['n' => 4, 'dropTiming' => $dropTiming], penalty: 10)
            : self::rules(countParams: ['n' => 4, 'dropTiming' => $dropTiming], missedWeek: $missedWeek, penalty: 10);
    }

    /**
     * The season with the first `$counted` of 5 weeks counted. East: aster, birch, cedar; West: dune, elm. Monday
     * night = venue "mon", Tuesday = "tue"; dune and elm play Tuesdays. A rotation of p1..p5.
     */
    private static function season(int $counted): LeagueInput
    {
        $c = self::COMPETITIVE;
        $monday = static fn (string $week): string => $week . '-mon';
        $tuesday = static fn (string $week): string => $week . '-tue';
        $cells = [
            // aster misses week 3's Monday and plays the make-up (the reader placed it in week 3)
            self::done('w1', 'aster', 3000, 'p1', $monday('w1'), $c),
            self::done('w2', 'aster', 3100, 'p2', $monday('w2'), $c),
            self::done('w3', 'aster', 3200, 'p3', 'make-up-w4', $c, makeUp: true),
            self::done('w4', 'aster', 2900, 'p4', $monday('w4'), $c),
            self::done('w5', 'aster', 3050, 'p5', $monday('w5'), $c),
            // birch: an unfinished week 2, and both nights of week 4
            self::done('w1', 'birch', 3300, 'p2', $monday('w1'), $c),
            self::unfinished('w2', 'birch', 450, 90, 500, 10, 'p3', $monday('w2'), $c),
            self::done('w3', 'birch', 3250, 'p4', $monday('w3'), $c),
            self::done('w4', 'birch', 3150, 'p5', $monday('w4'), $c),
            self::done('w4', 'birch', 3400, 'p5', $tuesday('w4'), $c),
            self::done('w5', 'birch', 3200, 'p1', $monday('w5'), $c),
            // cedar misses week 3
            self::done('w1', 'cedar', 3500, 'p3', $monday('w1'), $c),
            self::done('w2', 'cedar', 3400, 'p4', $monday('w2'), $c),
            self::done('w4', 'cedar', 3450, 'p1', $monday('w4'), $c),
            self::done('w5', 'cedar', 3600, 'p2', $monday('w5'), $c),
            // West plays Tuesdays
            self::done('w1', 'dune', 2800, 'p4', $tuesday('w1'), $c),
            self::done('w2', 'dune', 2850, 'p5', $tuesday('w2'), $c),
            self::done('w3', 'dune', 2950, 'p1', $tuesday('w3'), $c),
            self::done('w4', 'dune', 2700, 'p2', $tuesday('w4'), $c),
            self::done('w5', 'dune', 2750, 'p3', $tuesday('w5'), $c),
            self::done('w1', 'elm', 3600, 'p5', $tuesday('w1'), $c),
            self::done('w2', 'elm', 3700, 'p1', $tuesday('w2'), $c),
            self::done('w3', 'elm', 3650, 'p2', $tuesday('w3'), $c),
        ];

        return self::input(self::weeks(5, $counted), [
            self::team('aster', $c, 'east'),
            self::team('birch', $c, 'east'),
            self::team('cedar', $c, 'east'),
            self::team('dune', $c, 'west'),
            self::team('elm', $c, 'west'),
        ], $cells, [$c], ['east', 'west']);
    }
}
