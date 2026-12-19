<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueOverall;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\AllResultsOverall;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\NoOverall;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\CountbackTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\FewestWeeksTieBreak;
use SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak\MedianTimeTieBreak;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * The overall table (docs/features/leagues/moving-divisions.md Part 3): every team, each date with the value its
 * division gave it (own points per division), the best N of the overall, the league's tie-breaks. Made-up club, three
 * divisions with their own points (later places get the last number again):
 *   one   50, 47, 45      two   29, 27, 25      three 14, 13, 12
 *
 * Twelve dates. Dates 1-6: one = ana, ben, cid; two = dee; three = eve, fox. Dates 7-12: one = ana, cid; two = ben, dee
 * (ben moved down); three = eve, fox. ana misses date 12 (cid wins one alone).
 */
final class LeagueCalculatorOverallTest extends TestCase
{
    use LeagueCalculatorTesting;

    public function testTheOverallAddsTheBestTenOfEveryDivisionsPointsWithTheirMarks(): void
    {
        $result = self::compute(self::overallRules(['name' => 'Club ranking', 'n' => 10]), self::season());
        $overall = self::overall($result);

        self::assertSame('Club ranking', $overall->name);
        self::assertTrue($overall->first);
        self::assertTrue($overall->marks);
        self::assertNull($overall->table->divisionId);
        self::assertSame([12, 12], [$overall->table->weeksCounted, $overall->table->weeksCounting]);

        // ana 10 × 50; cid 50 + 5 × 47 + 4 × 45; ben 6 × 47 (one) + 4 × 29 (two); dee 6 × 29 + 4 × 27
        self::assertSame([
            'ana' => [1, 500],
            'cid' => [2, 465],
            'ben' => [3, 398],
            'dee' => [4, 282],
            'eve' => [5, 140],
            'fox' => [6, 130],
        ], self::ranks($overall->table));

        // Each value as its division gave it, marked with that division
        $ben = self::row($overall->table, 'ben');
        self::assertSame([47, 'one'], [$ben->cells['w1']->value, $ben->cells['w1']->divisionId]);
        self::assertSame([29, 'two'], [$ben->cells['w7']->value, $ben->cells['w7']->divisionId]);
        // Best 10 of 12: two of the 29s dropped
        self::assertSame(10, $ben->kept);
        self::assertCount(2, array_filter($ben->cells, static fn ($cell): bool => $cell->dropped));

        // A date played nowhere: the missed week in the field of the team's division now - 0 points, no mark
        $ana = self::row($overall->table, 'ana');
        self::assertSame(LeagueCellStatus::Dropped, $ana->cells['w12']->status);
        self::assertSame(0, $ana->cells['w12']->value);
        self::assertNull($ana->cells['w12']->divisionId);
        self::assertSame(11, $ana->played);

        // The division tables are untouched by it: one's table keeps the league's count (all 12) and its own points
        self::assertSame(6 * 45 + 5 * 47 + 50, self::row(self::table($result, 'one'), 'cid')->total);
        self::assertSame([], $result->warnings);
    }

    public function testWithoutItsOwnNTheOverallCountsByTheLeaguesRuleAndCanComeLast(): void
    {
        $overall = self::overall(self::compute(self::overallRules(['position' => 'last', 'marks' => false]), self::season()));

        self::assertNull($overall->name, 'empty = "Overall" in the reader\'s language');
        self::assertFalse($overall->first);
        self::assertFalse($overall->marks);
        // Every date counts (the league's best 12): cid's 6 × 45 + 5 × 47 + 50 beats ana's 11 × 50 + 0
        self::assertSame(['cid' => [1, 555], 'ana' => [2, 550]], array_slice(self::ranks($overall->table), 0, 2));
    }

    public function testAWeekCountsForTheOverallOnceEveryDivisionThatHasItCountsIt(): void
    {
        $input = self::season();
        $notYet = new LeagueInput(
            weeks: $input->weeks,
            divisions: $input->divisions,
            groups: $input->groups,
            entrants: $input->entrants,
            cells: $input->cells,
            countedByWeekDivision: [LeagueInput::weekDivisionKey('w12', 'three') => false],
        );
        $result = self::compute(self::overallRules(['n' => 10]), $notYet);
        $overall = self::overall($result);

        self::assertSame([11, 12], [$overall->table->weeksCounted, $overall->table->weeksCounting]);
        self::assertSame(LeagueCellStatus::NotCounted, self::row($overall->table, 'cid')->cells['w12']->status);
        // Division one counts its week 12 already
        self::assertSame(12, self::table($result, 'one')->weeksCounted);
    }

    public function testAWeekWithoutANightOfADivisionCountsOnceTheOthersCountIt(): void
    {
        // Division three's season ends after date 10 (no night of its own in weeks 11 and 12, so not counted for it):
        // the overall counts those weeks once one and two count them - by the league's count (all 12 dates)
        $result = self::compute(self::overallRules([]), self::shorterThree());
        $overall = self::overall($result);

        self::assertSame([10, 10], [self::table($result, 'three')->weeksCounted, self::table($result, 'three')->weeksCounting]);
        self::assertSame([12, 12], [$overall->table->weeksCounted, $overall->table->weeksCounting], 'the season is over for the overall too');

        // eve's weeks 11 and 12: her division has no night - not counted for her (neither missed nor asked for), so all
        // 10 of her division's dates are hers to keep
        $eve = self::row($overall->table, 'eve');
        self::assertSame(LeagueCellStatus::NotCounted, $eve->cells['w11']->status);
        self::assertSame(LeagueCellStatus::NotCounted, $eve->cells['w12']->status);
        self::assertNull($eve->cells['w12']->value);
        self::assertSame([10, 10, 140], [$eve->played, $eve->kept, $eve->total]);
        self::assertTrue($eve->complete);

        // ana's date 12: her division has it, she played nowhere - missed as before (0 points, counted against her)
        $ana = self::row($overall->table, 'ana');
        self::assertSame(LeagueCellStatus::Missed, $ana->cells['w12']->status);
        self::assertSame(0, $ana->cells['w12']->value);
        self::assertSame([11, 12], [$ana->played, $ana->kept]);
    }

    public function testATimeModeRanksATeamWhoseDivisionHasFewerWeeks(): void
    {
        // Total time, every date counts, a missed date has no time (not ranked until complete): eve's division has 10
        // dates, the overall 12 - her two dates without a night of her division must not keep her unranked
        $base = self::rules();
        $overallRule = new AllResultsOverall();
        $rules = new LeagueResolvedRules(
            scoring: $base->scoring,
            count: $base->count,
            missedWeek: $base->missedWeek,
            tieBreaks: $base->tieBreaks,
            sides: $base->sides,
            awards: $base->awards,
            roundRules: $base->roundRules,
            divisionsFrom: LeagueDivisionsFrom::Event,
            divisionTables: LeagueDivisionTables::PlayedHere,
            overall: new LeagueResolvedRule($overallRule, $overallRule->validate([])),
        );
        $overall = self::overall(self::compute($rules, self::shorterThree()));

        $eve = self::row($overall->table, 'eve');
        self::assertSame(LeagueCellStatus::NotCounted, $eve->cells['w11']->status);
        self::assertTrue($eve->complete);
        self::assertNotNull($eve->rank);
        self::assertSame(10 * 3000, $eve->total);

        // ana missed date 12 of her division: not complete, not ranked - a missed week stays missed
        $ana = self::row($overall->table, 'ana');
        self::assertSame(LeagueCellStatus::Missed, $ana->cells['w12']->status);
        self::assertFalse($ana->complete);
        self::assertNull($ana->rank);

        // Everybody else played every date of their division: ranked
        foreach (['ben', 'cid', 'dee', 'fox'] as $team) {
            self::assertNotNull(self::row($overall->table, $team)->rank, $team);
        }
    }

    public function testTeamModeTakesEachTeamsValuesFromItsOwnDivision(): void
    {
        $overall = self::overall(self::compute(self::overallRules(['n' => 10], LeagueDivisionsFrom::Team), self::season()));

        // ben is in two: only two's results are his (dates 7-12), the dates in one are wrong-division results
        $ben = self::row($overall->table, 'ben');
        self::assertSame([29, 'two'], [$ben->cells['w7']->value, $ben->cells['w7']->divisionId]);
        self::assertSame(LeagueCellStatus::Missed, $ben->cells['w1']->status);
        self::assertSame(6 * 29, $ben->total);
    }

    public function testOneDivisionOrNoneMakesNoOverallButTellsTheOrganiser(): void
    {
        $cells = [self::done('w1', 'ana', 3000, division: 'one'), self::done('w1', 'ben', 3100, division: 'one')];
        $result = self::compute(self::overallRules([]), self::input(self::weeks(1), [self::team('ana', 'one'), self::team('ben', 'one')], $cells, ['one']));

        self::assertNull($result->overall);
        self::assertSame([LeagueWarningKind::OverallNeedsDivisions], array_map(static fn ($warning): LeagueWarningKind => $warning->kind, $result->warnings));

        // "none" (the default): nothing, not a word
        $base = self::overallRules([]);
        $none = new NoOverall();
        $result = self::compute(self::withOverall($base, new LeagueResolvedRule($none, [])), self::season());
        self::assertNull($result->overall);
        self::assertSame([], $result->warnings);
    }

    public function testTiesShareAPlaceUnlessTheLeaguesTieBreaksSplitThem(): void
    {
        // eve and fox both win three on alternate dates: equal totals share the place
        $cells = [];

        foreach (range(1, 4) as $date) {
            $winner = $date % 2 === 1 ? 'eve' : 'fox';
            $other = $winner === 'eve' ? 'fox' : 'eve';
            $cells[] = self::done('w' . $date, $winner, 3000, round: 'w' . $date . '-three', division: 'three');
            $cells[] = self::done('w' . $date, $other, 3100, round: 'w' . $date . '-three', division: 'three');
            $cells[] = self::done('w' . $date, 'ana', 3000, round: 'w' . $date . '-one', division: 'one');
        }

        $overall = self::overall(self::compute(self::overallRules([]), self::input(self::weeks(4), [self::team('ana', 'one'), self::team('eve', 'three'), self::team('fox', 'three')], $cells, ['one', 'three'])));

        self::assertSame(['ana' => [1, 200], 'eve' => [2, 54], 'fox' => [2, 54]], self::ranks($overall->table));
    }

    public function testCountbackAndMedianTimeReadTheOverallsCells(): void
    {
        // eve wins dates 1-2 in 3000, fox dates 3-4 in 2900, the other one 3100 each time: 14, 14, 13, 13 for both
        $cells = [];

        foreach (range(1, 4) as $date) {
            $winner = $date <= 2 ? 'eve' : 'fox';
            $other = $winner === 'eve' ? 'fox' : 'eve';
            $cells[] = self::done('w' . $date, $winner, $date <= 2 ? 3000 : 2900, round: 'w' . $date . '-three', division: 'three');
            $cells[] = self::done('w' . $date, $other, 3100, round: 'w' . $date . '-three', division: 'three');
            $cells[] = self::done('w' . $date, 'ana', 3000, round: 'w' . $date . '-one', division: 'one');
        }

        $input = self::input(self::weeks(4), [self::team('ana', 'one'), self::team('eve', 'three'), self::team('fox', 'three')], $cells, ['one', 'three']);

        // Countback: the same values one by one - still shared
        $countback = self::overall(self::compute(self::overallRules([], tieBreaks: [new CountbackTieBreak()]), $input));
        self::assertSame(['ana' => [1, 200], 'eve' => [2, 54], 'fox' => [2, 54]], self::ranks($countback->table));

        // Then the median time: fox (3100 + 2900) / 2 = 3000 before eve (3000 + 3100) / 2 = 3050
        $median = self::overall(self::compute(self::overallRules([], tieBreaks: [new CountbackTieBreak(), new MedianTimeTieBreak()]), $input));
        self::assertSame(['ana' => [1, 200], 'fox' => [2, 54], 'eve' => [3, 54]], self::ranks($median->table));
    }

    /**
     * A club's "half of the rounds": gus played 3 dates in one and 4 in two, hal 5 in three - of 12, 6 are asked for.
     */
    public function testItsOwnMinimumCountsTheDatesOfEveryDivisionAndLeavesTheDivisionTablesAlone(): void
    {
        $season = self::season();
        $cells = $season->cells;

        foreach (['gus' => ['one' => [1, 2, 3], 'two' => [7, 8, 9, 10]], 'hal' => ['three' => [1, 2, 3, 4, 5]]] as $player => $divisions) {
            foreach ($divisions as $division => $dates) {
                foreach ($dates as $date) {
                    $cells[] = self::done('w' . $date, $player, 3500, round: 'w' . $date . '-' . $division, division: $division);
                }
            }
        }

        $input = self::input(self::weeks(12), [...array_values($season->entrants), self::team('gus', 'two'), self::team('hal', 'three')], $cells, ['one', 'two', 'three']);

        foreach ([['minWeeks' => 6], ['minWeeks' => 6, 'n' => 10]] as $params) {
            $result = self::compute(self::overallRules($params), $input);
            $overall = self::overall($result)->table;

            self::assertSame(7, self::row($overall, 'gus')->played);
            self::assertNotNull(self::row($overall, 'gus')->rank);
            self::assertSame(5, self::row($overall, 'hal')->played);
            self::assertNull(self::row($overall, 'hal')->rank);
            self::assertSame('hal', $overall->rows[count($overall->rows) - 1]->entrantId);
            self::assertSame(range(1, 7), array_map(static fn ($row): null|int => $row->rank, array_slice($overall->rows, 0, 7)));

            // 3, 4 and 5 dates: ranked in the division tables as without it, to the last cell
            foreach (['one' => 'gus', 'two' => 'gus', 'three' => 'hal'] as $division => $player) {
                self::assertNotNull(self::row(self::table($result, $division), $player)->rank, $division);
            }

            self::assertEquals(self::compute(self::overallRules([]), $input)->tables, $result->tables);
        }
    }

    /**
     * Equal totals: fewer dates played, then the better results one by one, then the median time - the club's order.
     */
    public function testTheWholeTieOrder(): void
    {
        // Best 3 count. Everybody has 10 + 8 + 6 = 24 or 8 + 8 + 8 = 24 points:
        //   cid  10 8 6      3 dates                                           ana  10 8 6 + 4   4 dates
        //   dee  8 8 8       3 dates, its best result is worse than cid's      ben  10 8 6       3 dates, slower than cid
        $points = ['ana' => [10, 8, 6, 4], 'ben' => [10, 8, 6], 'cid' => [10, 8, 6], 'dee' => [8, 8, 8]];
        $mode = new PointsTableScoring();
        $cells = [];
        $date = 0;

        // Each result is a night of its own: the place (so the points) comes from faster guests in front
        foreach ($points as $player => $values) {
            foreach ($values as $index => $value) {
                $week = 'w' . ($index + 1);
                $round = $week . '-' . $player;
                $seconds = ['ana' => 2000, 'ben' => 3100, 'cid' => 3000, 'dee' => 1000][$player];
                $cells[] = self::done($week, $player, $seconds, round: $round, division: $player);

                for ($guest = 0; $guest < (10 - $value) / 2; $guest++) {
                    $cells[] = self::done($week, 'guest' . $date++, 100 + $guest, round: $round, division: $player);
                }
            }
        }

        $teams = array_map(static fn (string $player): LeagueEntrantInput => self::team($player, $player), array_keys($points));

        for ($guest = 0; $guest < $date; $guest++) {
            $teams[] = self::team('guest' . $guest, 'ana');
        }

        $input = self::input(self::weeks(4), $teams, $cells, array_keys($points));
        $order = static function (array $tieBreaks) use ($input, $mode): array {
            $base = self::overallRules(['n' => 3, 'minWeeks' => 3], tieBreaks: $tieBreaks);
            $rules = new LeagueResolvedRules(
                scoring: new LeagueResolvedRule($mode, $mode->validate(['table' => [10, 8, 6, 4]])),
                count: $base->count,
                missedWeek: $base->missedWeek,
                tieBreaks: $base->tieBreaks,
                sides: $base->sides,
                awards: $base->awards,
                roundRules: $base->roundRules,
                divisionsFrom: $base->divisionsFrom,
                divisionTables: $base->divisionTables,
                overall: $base->overall,
                overallCount: $base->overallCount,
            );

            return self::ranks(self::overall(self::compute($rules, $input))->table);
        };

        $places = static fn (array $ranks): array => array_map(static fn (array $row): null|int => $row[0], array_intersect_key($ranks, $points));
        self::assertSame(['ana' => 1, 'ben' => 1, 'cid' => 1, 'dee' => 1], $places($order([])), 'the same total');
        self::assertSame(['ben' => 1, 'cid' => 1, 'dee' => 1, 'ana' => 4], $places($order([new FewestWeeksTieBreak()])));
        self::assertSame(['ben' => 1, 'cid' => 1, 'dee' => 3, 'ana' => 4], $places($order([new FewestWeeksTieBreak(), new CountbackTieBreak()])));
        self::assertSame(['cid' => 1, 'ben' => 2, 'dee' => 3, 'ana' => 4], $places($order([new FewestWeeksTieBreak(), new CountbackTieBreak(), new MedianTimeTieBreak()])));
    }

    /**
     * @param array<string, mixed> $overallParams
     * @param list<\SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak> $tieBreaks
     */
    private static function overallRules(array $overallParams, LeagueDivisionsFrom $from = LeagueDivisionsFrom::Event, array $tieBreaks = []): LeagueResolvedRules
    {
        $mode = new PointsTableScoring();
        $base = self::rules(scoring: $mode, countParams: ['n' => 12], tieBreaks: array_map(static fn ($tieBreak): array => [$tieBreak, []], $tieBreaks));
        $table = static fn (array $points): LeagueResolvedRule => new LeagueResolvedRule($mode, $mode->validate(['table' => $points, 'afterTable' => PointsTableScoring::AFTER_TABLE_LAST]));
        $overall = new AllResultsOverall();
        $resolvedOverall = new LeagueResolvedRule($overall, $overall->validate($overallParams));

        return new LeagueResolvedRules(
            scoring: $base->scoring,
            count: $base->count,
            missedWeek: $base->missedWeek,
            tieBreaks: $base->tieBreaks,
            sides: $base->sides,
            awards: $base->awards,
            roundRules: $base->roundRules,
            divisionsFrom: $from,
            divisionTables: LeagueDivisionTables::PlayedHere,
            divisionScoring: [
                'one' => $table([50, 47, 45]),
                'two' => $table([29, 27, 25]),
                'three' => $table([14, 13, 12]),
            ],
            overall: $resolvedOverall,
            overallCount: $overall->count($base->count, $resolvedOverall->params),
        );
    }

    /**
     * @param LeagueResolvedRule<\SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRule> $overall
     */
    private static function withOverall(LeagueResolvedRules $rules, LeagueResolvedRule $overall): LeagueResolvedRules
    {
        return new LeagueResolvedRules(
            scoring: $rules->scoring,
            count: $rules->count,
            missedWeek: $rules->missedWeek,
            tieBreaks: $rules->tieBreaks,
            sides: $rules->sides,
            awards: $rules->awards,
            roundRules: $rules->roundRules,
            divisionsFrom: $rules->divisionsFrom,
            divisionTables: $rules->divisionTables,
            divisionScoring: $rules->divisionScoring,
            overall: $overall,
        );
    }

    private static function overall(LeagueResult $result): LeagueOverall
    {
        self::assertNotNull($result->overall);

        return $result->overall;
    }

    /**
     * The season with division three ending after date 10: no night of its own in weeks 11 and 12.
     */
    private static function shorterThree(): LeagueInput
    {
        $input = self::season();

        return new LeagueInput(
            weeks: $input->weeks,
            divisions: $input->divisions,
            groups: $input->groups,
            entrants: $input->entrants,
            cells: array_values(array_filter($input->cells, static fn (LeagueRoundCell $cell): bool => $cell->divisionId !== 'three' || !in_array($cell->weekId, ['w11', 'w12'], true))),
            outsideSeasonByWeekDivision: [LeagueInput::weekDivisionKey('w11', 'three') => true, LeagueInput::weekDivisionKey('w12', 'three') => true],
            countedByWeekDivision: [LeagueInput::weekDivisionKey('w11', 'three') => false, LeagueInput::weekDivisionKey('w12', 'three') => false],
        );
    }

    private static function season(): LeagueInput
    {
        $cells = [];
        $night = static fn (int $date, string $division, array $players): array => array_map(
            static fn (string $player, int $place): LeagueRoundCell => self::done('w' . $date, $player, 3000 + $place * 30, round: 'w' . $date . '-' . $division, division: $division),
            $players,
            array_keys($players),
        );

        foreach (range(1, 12) as $date) {
            $one = match (true) {
                $date <= 6 => ['ana', 'ben', 'cid'],
                $date === 12 => ['cid'],
                default => ['ana', 'cid'],
            };
            array_push($cells, ...$night($date, 'one', $one));
            array_push($cells, ...$night($date, 'two', $date <= 6 ? ['dee'] : ['ben', 'dee']));
            array_push($cells, ...$night($date, 'three', ['eve', 'fox']));
        }

        /** @var list<LeagueEntrantInput> $teams */
        $teams = [
            self::team('ana', 'one'),
            self::team('ben', 'two'),
            self::team('cid', 'one'),
            self::team('dee', 'two'),
            self::team('eve', 'three'),
            self::team('fox', 'three'),
        ];

        return self::input(self::weeks(12), $teams, $cells, ['one', 'two', 'three']);
    }
}
