<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;

/**
 * Points per division (docs/features/leagues/moving-divisions.md Part 2, "score once"): each division scores its
 * (week, division) field with its own points table, places after the table get the last number again. Made-up club
 * with three divisions (one, two, three) and the tables of the design:
 *   one   50, 47, 45, 43, 41, 39, 37, 35, 33, 31, later 31
 *   two   29, 27, 25, 23, 21, 19, 18, 17, 16, 15, later 15
 *   three 14, 13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, later 2
 *
 * Week 1: eleven players in one (ivo is 11th), three in two (rex first), two in three (una first both weeks).
 * Week 2: ivo moves down to two and wins it, rex moves up to one and wins it; three as in week 1.
 */
final class LeagueCalculatorPointsPerDivisionTest extends TestCase
{
    use LeagueCalculatorTesting;

    private const array ONE = ['ada', 'bea', 'cy', 'dot', 'eli', 'fay', 'gil', 'hux', 'ian', 'jo', 'ivo'];

    public function testEachDivisionScoresWithItsOwnTableAndLaterPlacesGetTheLastNumber(): void
    {
        $result = self::compute(self::rules3(LeagueDivisionTables::PlayedHere), self::season());

        $one = self::table($result, 'one');
        // 11th of ten places: the last number again
        self::assertSame(31, self::row($one, 'ivo')->cells['w1']->value);
        self::assertSame(50, self::row($one, 'ada')->cells['w1']->value);
        // rex wins one in week 2 - one's 50, not two's 29
        self::assertSame(50, self::row($one, 'rex')->cells['w2']->value);
        self::assertSame(47, self::row($one, 'ada')->cells['w2']->value, 'ada is second behind rex');
        self::assertSame(LeagueCellStatus::PlayedElsewhere, self::row($one, 'rex')->cells['w1']->status);

        $two = self::table($result, 'two');
        self::assertSame(29, self::row($two, 'rex')->cells['w1']->value);
        self::assertSame(29, self::row($two, 'ivo')->cells['w2']->value, 'ivo wins two in week 2');
        self::assertSame(27, self::row($two, 'sol')->cells['w2']->value);
        self::assertSame(25, self::row($two, 'tam')->cells['w2']->value);

        $three = self::table($result, 'three');
        self::assertSame(['una' => [1, 28], 'val' => [2, 26]], self::ranks($three));
        self::assertSame([], $result->warnings);
    }

    public function testNowAllShowsAWeekWithTheValueOfTheDivisionItWasPlayedIn(): void
    {
        $result = self::compute(self::rules3(LeagueDivisionTables::NowAll), self::season());

        // ivo plays in two now: 31 earned in one (its table) + 29 in two
        $ivo = self::row(self::table($result, 'two'), 'ivo');
        self::assertSame(31, $ivo->cells['w1']->value);
        self::assertSame('one', $ivo->cells['w1']->divisionId);
        self::assertSame(60, $ivo->total);

        // rex plays in one now: 29 from two + 50 from one
        self::assertSame(79, self::row(self::table($result, 'one'), 'rex')->total);
    }

    public function testDivisionsFromTheTeamUseTheTableOfTheTeamsDivision(): void
    {
        // Team mode: the cells of a team's own division only - ivo (now in two) keeps two's 29, rex (now in one) one's 50
        $rules = self::rules3(LeagueDivisionTables::PlayedHere, LeagueDivisionsFrom::Team);
        $result = self::compute($rules, self::season());

        self::assertSame(29, self::row(self::table($result, 'two'), 'ivo')->cells['w2']->value);
        self::assertSame(50, self::row(self::table($result, 'one'), 'rex')->cells['w2']->value);
        self::assertSame(['una' => [1, 28], 'val' => [2, 26]], self::ranks(self::table($result, 'three')));
    }

    private static function rules3(LeagueDivisionTables $choice, LeagueDivisionsFrom $from = LeagueDivisionsFrom::Event): LeagueResolvedRules
    {
        $mode = new PointsTableScoring();
        $base = self::rules(scoring: $mode, countParams: ['n' => 2]);
        $table = static fn (array $points): LeagueResolvedRule => new LeagueResolvedRule($mode, $mode->validate(['table' => $points, 'afterTable' => PointsTableScoring::AFTER_TABLE_LAST]));

        return new LeagueResolvedRules(
            scoring: $base->scoring,
            count: $base->count,
            missedWeek: $base->missedWeek,
            tieBreaks: $base->tieBreaks,
            sides: $base->sides,
            awards: $base->awards,
            roundRules: $base->roundRules,
            divisionsFrom: $from,
            divisionTables: $choice,
            divisionScoring: [
                'one' => $table([50, 47, 45, 43, 41, 39, 37, 35, 33, 31]),
                'two' => $table([29, 27, 25, 23, 21, 19, 18, 17, 16, 15]),
                'three' => $table([14, 13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2]),
            ],
        );
    }

    /**
     * Teams are in the division they play in now (ivo two, rex one).
     */
    private static function season(): LeagueInput
    {
        $cells = [];
        $night = static fn (string $week, string $division, array $players): array => array_map(
            static fn (string $player, int $place): \SpeedPuzzling\Web\Results\League\LeagueRoundCell => self::done($week, $player, 3000 + $place * 30, round: $week . '-night', division: $division),
            $players,
            array_keys($players),
        );

        array_push($cells, ...$night('w1', 'one', self::ONE));
        array_push($cells, ...$night('w1', 'two', ['rex', 'sol', 'tam']));
        array_push($cells, ...$night('w1', 'three', ['una', 'val']));
        array_push($cells, ...$night('w2', 'one', ['rex', ...array_slice(self::ONE, 0, 10)]));
        array_push($cells, ...$night('w2', 'two', ['ivo', 'sol', 'tam']));
        array_push($cells, ...$night('w2', 'three', ['una', 'val']));

        $teams = array_map(static fn (string $player): \SpeedPuzzling\Web\Results\League\LeagueEntrantInput => self::team($player, $player === 'ivo' ? 'two' : 'one'), self::ONE);
        $teams[] = self::team('rex', 'one');
        $teams[] = self::team('sol', 'two');
        $teams[] = self::team('tam', 'two');
        $teams[] = self::team('una', 'three');
        $teams[] = self::team('val', 'three');

        return self::input(self::weeks(2), $teams, $cells, ['one', 'two', 'three']);
    }
}
