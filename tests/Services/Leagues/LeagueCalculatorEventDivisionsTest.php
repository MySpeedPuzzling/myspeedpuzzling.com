<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * Divisions from the event (docs/features/leagues/moving-divisions.md Part 1, Part 5 "score once, show many times"): a
 * week's value is computed once in the division the player played in that night, and each division table picks rows and
 * cells by `divisionTables`. The real shape with made-up names: three divisions (gold, silver, bronze) play ONE shared
 * night a week, each player in the event division of their entry; dan moves up from silver to gold after week 2, cleo
 * down from gold to silver. Points table 25, 18, 15, … per division and week, best 4 of 4.
 *
 * Week by week (seconds → points in the division's field that night):
 *   w1 gold ada 3000 (25) ben 3100 (18) cleo 3200 (15) | silver dan 3300 (25) eve 3400 (18) finn 3500 (15) | bronze gus 4000 (25) hal 4100 (18)
 *   w2 gold cleo 3000 (25) ada 3050 (18) ben 3150 (15) | silver dan 3250 (25) eve 3300 (18) finn 3600 (15) | bronze hal 3900 (25) gus 4050 (18)
 *   w3 gold dan 2900 (25) ada 3000 (18) ben 3100 (15)  | silver cleo 3100 (25) eve 3200 (18) finn 3400 (15) | bronze gus 4000 (25), hal missed
 *   w4 gold ada 2950 (25) dan 3000 (18) ben 3050 (15)  | silver eve 3150 (25) cleo 3250 (18), finn missed  | bronze gus 3950 (25) hal 4000 (18)
 */
final class LeagueCalculatorEventDivisionsTest extends TestCase
{
    use LeagueCalculatorTesting;

    public function testPlayedHereShowsEveryoneWhoPlayedInTheDivisionWithTheirPointsFromIt(): void
    {
        $result = self::compute(self::eventRules(LeagueDivisionTables::PlayedHere), self::season());

        // gold: ada 25+18+18+25, ben 18+15+15+15, dan (from week 3) 25+18, cleo (weeks 1-2) 15+25
        $gold = self::table($result, 'gold');
        self::assertSame(['ada' => [1, 86], 'ben' => [2, 63], 'dan' => [3, 43], 'cleo' => [4, 40]], self::ranks($gold));
        $dan = self::row($gold, 'dan');
        self::assertSame(LeagueCellStatus::PlayedElsewhere, $dan->cells['w1']->status);
        self::assertSame('silver', $dan->cells['w1']->divisionId, 'the mark says where the week was played');
        self::assertSame(0, $dan->cells['w1']->value, 'valued as a missed week of points - no points here');
        self::assertSame(LeagueCellStatus::Scored, $dan->cells['w3']->status);
        self::assertNull($dan->cells['w3']->divisionId, 'its own division carries no mark');
        self::assertSame(2, $dan->played);
        self::assertSame(LeagueCellStatus::PlayedElsewhere, self::row($gold, 'cleo')->cells['w4']->status);

        // silver: eve 18+18+18+25, dan 25+25, finn 15+15+15 + missed, cleo 25+18
        $silver = self::table($result, 'silver');
        self::assertSame(['eve' => [1, 79], 'dan' => [2, 50], 'finn' => [3, 45], 'cleo' => [4, 43]], self::ranks($silver));
        self::assertSame(LeagueCellStatus::Missed, self::row($silver, 'finn')->cells['w4']->status);

        // bronze: nobody moved
        self::assertSame(['gus' => [1, 93], 'hal' => [2, 61]], self::ranks(self::table($result, 'bronze')));
        self::assertSame([], $result->warnings);
    }

    public function testNowHereShowsOnlyTheTeamsNowInTheDivisionWithTheirPointsFromIt(): void
    {
        $result = self::compute(self::eventRules(LeagueDivisionTables::NowHere), self::season());

        $gold = self::table($result, 'gold');
        self::assertSame(['ada' => [1, 86], 'ben' => [2, 63], 'dan' => [3, 43]], self::ranks($gold), 'cleo plays in silver now');
        self::assertSame(LeagueCellStatus::PlayedElsewhere, self::row($gold, 'dan')->cells['w2']->status);
        self::assertSame('silver', self::row($gold, 'dan')->cells['w2']->divisionId);

        $silver = self::table($result, 'silver');
        self::assertSame(['eve' => [1, 79], 'finn' => [2, 45], 'cleo' => [3, 43]], self::ranks($silver));
        self::assertSame('gold', self::row($silver, 'cleo')->cells['w1']->divisionId);
    }

    public function testNowAllShowsTheTeamsNowInTheDivisionWithTheirPointsFromEveryDivision(): void
    {
        $result = self::compute(self::eventRules(LeagueDivisionTables::NowAll), self::season());

        // gold: dan 25 (silver) + 25 (silver) + 25 + 18
        $gold = self::table($result, 'gold');
        self::assertSame(['dan' => [1, 93], 'ada' => [2, 86], 'ben' => [3, 63]], self::ranks($gold));
        $dan = self::row($gold, 'dan');
        self::assertSame(LeagueCellStatus::Scored, $dan->cells['w1']->status);
        self::assertSame(25, $dan->cells['w1']->value);
        self::assertSame('silver', $dan->cells['w1']->divisionId, 'every value names the division it was won in');
        self::assertSame('gold', $dan->cells['w3']->divisionId);
        self::assertSame(4, $dan->played);

        // silver: cleo 15 (gold) + 25 (gold) + 25 + 18
        self::assertSame(['cleo' => [1, 83], 'eve' => [2, 79], 'finn' => [3, 45]], self::ranks(self::table($result, 'silver')));
        self::assertSame(['gus' => [1, 93], 'hal' => [2, 61]], self::ranks(self::table($result, 'bronze')));
    }

    public function testAWeekIsScoredOnceInItsDivisionWhateverTheTableShows(): void
    {
        // The field of a division's week is the same in every choice: dan's 2900 in week 3 beats gold, not silver
        foreach (LeagueDivisionTables::cases() as $choice) {
            $gold = self::table(self::compute(self::eventRules($choice), self::season()), 'gold');
            self::assertSame(25, self::row($gold, 'dan')->cells['w3']->value, $choice->value);
            self::assertSame(18, self::row($gold, 'ada')->cells['w3']->value, $choice->value);
        }
    }

    public function testResultsInTwoDivisionsInOneWeekAreToldAndEachDivisionKeepsItsOwn(): void
    {
        $season = self::season();
        $input = new LeagueInput($season->weeks, $season->divisions, $season->groups, $season->entrants, [
            ...$season->cells,
            // dan also played the bronze table's night of week 4 (a second entry in the same evening)
            self::done('w4', 'dan', 3900, round: 'w4-night-b', division: 'bronze'),
        ]);
        $result = self::compute(self::eventRules(LeagueDivisionTables::PlayedHere), $input);

        self::assertContainsEquals(new LeagueWarning(LeagueWarningKind::PlayedTwice, weekId: 'w4', entrantId: 'dan'), $result->warnings);
        self::assertSame(18, self::row(self::table($result, 'gold'), 'dan')->cells['w4']->value);
        self::assertSame(25, self::row(self::table($result, 'bronze'), 'dan')->cells['w4']->value);
    }

    public function testTeamModeIgnoresTheTableChoice(): void
    {
        // Divisions from the team: dan's silver results never reach the gold table, cleo's gold ones never silver
        $result = self::compute(self::rules(scoring: new PointsTableScoring(), countParams: ['n' => 4]), self::season());

        self::assertSame(['ada', 'ben', 'dan'], array_keys(self::ranks(self::table($result, 'gold'))));
        self::assertSame(['eve', 'finn', 'cleo'], array_keys(self::ranks(self::table($result, 'silver'))));
        self::assertNull(self::row(self::table($result, 'gold'), 'dan')->cells['w1']->divisionId);
        self::assertSame(LeagueCellStatus::Missed, self::row(self::table($result, 'gold'), 'dan')->cells['w1']->status);
    }

    private static function eventRules(LeagueDivisionTables $choice): LeagueResolvedRules
    {
        $rules = self::rules(scoring: new PointsTableScoring(), countParams: ['n' => 4]);

        return new LeagueResolvedRules(
            scoring: $rules->scoring,
            count: $rules->count,
            missedWeek: $rules->missedWeek,
            tieBreaks: $rules->tieBreaks,
            sides: $rules->sides,
            awards: $rules->awards,
            roundRules: $rules->roundRules,
            divisionsFrom: LeagueDivisionsFrom::Event,
            divisionTables: $choice,
        );
    }

    /**
     * Teams are in the division they play in now (dan gold, cleo silver); every cell in the division of its entry.
     */
    private static function season(): LeagueInput
    {
        $weeks = [
            1 => ['gold' => ['ada' => 3000, 'ben' => 3100, 'cleo' => 3200], 'silver' => ['dan' => 3300, 'eve' => 3400, 'finn' => 3500], 'bronze' => ['gus' => 4000, 'hal' => 4100]],
            2 => ['gold' => ['cleo' => 3000, 'ada' => 3050, 'ben' => 3150], 'silver' => ['dan' => 3250, 'eve' => 3300, 'finn' => 3600], 'bronze' => ['hal' => 3900, 'gus' => 4050]],
            3 => ['gold' => ['dan' => 2900, 'ada' => 3000, 'ben' => 3100], 'silver' => ['cleo' => 3100, 'eve' => 3200, 'finn' => 3400], 'bronze' => ['gus' => 4000]],
            4 => ['gold' => ['ada' => 2950, 'dan' => 3000, 'ben' => 3050], 'silver' => ['eve' => 3150, 'cleo' => 3250], 'bronze' => ['gus' => 3950, 'hal' => 4000]],
        ];
        $cells = [];

        foreach ($weeks as $week => $divisions) {
            foreach ($divisions as $division => $times) {
                foreach ($times as $player => $seconds) {
                    // One shared night per week for all three divisions
                    $cells[] = self::done('w' . $week, $player, $seconds, round: 'w' . $week . '-night', division: $division);
                }
            }
        }

        return self::input(self::weeks(4), [
            self::team('ada', 'gold'),
            self::team('ben', 'gold'),
            self::team('dan', 'gold'),
            self::team('cleo', 'silver'),
            self::team('eve', 'silver'),
            self::team('finn', 'silver'),
            self::team('gus', 'bronze'),
            self::team('hal', 'bronze'),
        ], $cells, ['gold', 'silver', 'bronze']);
    }
}
