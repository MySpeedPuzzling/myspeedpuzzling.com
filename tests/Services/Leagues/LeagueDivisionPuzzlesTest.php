<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueNightPuzzles;
use SpeedPuzzling\Web\Results\League\LeaguePuzzleTime;
use SpeedPuzzling\Web\Results\League\LeaguePuzzleTopTime;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionPuzzles;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleSource;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * "Puzzles this season" (league-division-puzzles): which puzzles a division shows and the fastest teams per puzzle.
 * A rotation league like the real one: Competitive (C) and Development (D) share one night a week.
 */
final class LeagueDivisionPuzzlesTest extends TestCase
{
    private const array DIVISIONS = ['c', 'd'];

    public function testANightOfOneDivisionGivesItsPuzzlesToThatDivisionOnly(): void
    {
        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, [new LeagueNightPuzzles('r1', ['c'], ['p1', 'p2'])], [], []);

        self::assertSame(['p1', 'p2'], $resolution->shownIn('c'));
        self::assertSame([], $resolution->shownIn('d'));
        self::assertSame(LeagueDivisionPuzzleSource::Night, $resolution->decisions['c']['p1']->source());
        self::assertNull($resolution->decisions['d']['p1']->automatic);
        self::assertSame([], $resolution->notAssigned);
    }

    public function testASharedNightsPuzzleGoesToTheDivisionsWhoseTeamsPlayedIt(): void
    {
        $nights = [new LeagueNightPuzzles('r1', ['c', 'd'], ['p1', 'p2', 'p3'])];

        // p1: a Competitive team, p2: teams of both, p3: nobody yet
        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, $nights, [['c', 'p1'], ['c', 'p2'], ['d', 'p2'], ['d', 'p2']], []);

        self::assertSame(['p1', 'p2'], $resolution->shownIn('c'));
        self::assertSame(['p2'], $resolution->shownIn('d'));
        self::assertSame(LeagueDivisionPuzzleSource::Results, $resolution->decisions['c']['p1']->source());
        self::assertSame(['p3'], $resolution->notAssigned);
        self::assertTrue($resolution->decisions['c']['p3']->notAssigned);
        self::assertTrue($resolution->decisions['d']['p3']->notAssigned);
        self::assertFalse($resolution->decisions['d']['p1']->notAssigned, 'p1 is shown in a division - assigned');
    }

    public function testAResultCountsOnlyForAPuzzleOfANightSharedWithThatDivision(): void
    {
        // p1: a night of c only; p2: a night shared by c and e - a d team's time on either (a make-up, a substitute
        // elsewhere) never puts it into d
        $nights = [new LeagueNightPuzzles('r1', ['c'], ['p1']), new LeagueNightPuzzles('r2', ['c', 'e'], ['p2'])];

        $resolution = LeagueDivisionPuzzles::resolve(['c', 'd', 'e'], $nights, [['d', 'p1'], ['d', 'p2'], ['e', 'p2']], []);

        self::assertSame([], $resolution->shownIn('d'));
        self::assertSame(['p1'], $resolution->shownIn('c'));
        self::assertSame(['p2'], $resolution->shownIn('e'));
        self::assertNull($resolution->decisions['d']['p2']->automatic);
        self::assertSame([], $resolution->notAssigned, 'p2 is shown in e');
    }

    public function testTheOrganisersChoiceWinsOverNightsAndResults(): void
    {
        $nights = [new LeagueNightPuzzles('r1', ['c'], ['p1']), new LeagueNightPuzzles('r2', ['c', 'd'], ['p2'])];

        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, $nights, [['c', 'p2']], [
            'c|p1' => false, // not shown, although its night is Competitive's
            'd|p1' => true, // shown in Development, although it was never its night
            'c|p2' => false, // not shown, although a Competitive team played it
        ]);

        self::assertSame([], $resolution->shownIn('c'));
        self::assertSame(['p1'], $resolution->shownIn('d'));
        self::assertSame(LeagueDivisionPuzzleSource::Choice, $resolution->decisions['d']['p1']->source());
        self::assertNull($resolution->decisions['c']['p1']->source());
        self::assertSame(LeagueDivisionPuzzleSource::Night, $resolution->decisions['c']['p1']->automatic, 'the automatic decision stays readable for the organiser page');
        // p2: shown nowhere on purpose (a choice, a time) - decided, nothing to assign
        self::assertSame([], $resolution->notAssigned);
        self::assertFalse($resolution->decisions['d']['p2']->notAssigned);
    }

    public function testAPuzzleNotShownByChoiceInEveryDivisionOfItsNightIsDecided(): void
    {
        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, [new LeagueNightPuzzles('r1', ['c', 'd'], ['p1'])], [], ['c|p1' => false, 'd|p1' => false]);

        self::assertSame([], $resolution->notAssigned);
        self::assertSame([], $resolution->shownIn('c'));
        self::assertSame([], $resolution->shownIn('d'));
    }

    public function testOneNotShownChoiceDecidesASharedPuzzle(): void
    {
        // Not shown in c, nothing in d, no time: kept out on purpose - no badge, no warning
        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, [new LeagueNightPuzzles('r1', ['c', 'd'], ['p1', 'p2'])], [], ['c|p1' => false]);

        self::assertSame(['p2'], $resolution->notAssigned);
        self::assertFalse($resolution->decisions['d']['p1']->notAssigned);
        self::assertSame([], $resolution->shownIn('d'));
    }

    public function testAChoiceForAPuzzleNoNightHoldsIsIgnored(): void
    {
        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, [new LeagueNightPuzzles('r1', ['c'], ['p1'])], [['c', 'gone']], ['d|gone' => true]);

        self::assertSame(['p1'], $resolution->order);
        self::assertSame([], $resolution->shownIn('d'));
        self::assertArrayNotHasKey('gone', $resolution->decisions['d']);
    }

    public function testOrderIsTheFirstNightThenTheRoundsOrderOncePerPuzzle(): void
    {
        $nights = [
            new LeagueNightPuzzles('r1', ['c'], ['p3', 'p1']),
            new LeagueNightPuzzles('r2', ['c'], ['p2', 'p3']),
            new LeagueNightPuzzles('r3', ['d'], ['p1']),
        ];

        $resolution = LeagueDivisionPuzzles::resolve(self::DIVISIONS, $nights, [], []);

        self::assertSame(['p3', 'p1', 'p2'], $resolution->order);
        self::assertSame(['p3', 'p1', 'p2'], $resolution->shownIn('c'));
        self::assertSame(['p1'], $resolution->shownIn('d'));
    }

    public function testAHiddenPuzzleIsLeftOutEntirely(): void
    {
        $resolution = LeagueDivisionPuzzles::resolve(
            self::DIVISIONS,
            [new LeagueNightPuzzles('r1', ['c', 'd'], ['p1', 'secret'])],
            [['c', 'secret'], ['c', 'p1']],
            ['d|secret' => true],
            ['secret' => true],
        );

        self::assertSame(['p1'], $resolution->order);
        self::assertSame(['p1'], $resolution->shownIn('c'));
        self::assertSame([], $resolution->shownIn('d'));
        self::assertSame([], $resolution->notAssigned);
    }

    public function testALeagueWithoutDivisionsShowsEveryPuzzle(): void
    {
        $resolution = LeagueDivisionPuzzles::resolve([''], [new LeagueNightPuzzles('r1', [''], ['p1', 'p2'])], [], []);

        self::assertSame(['p1', 'p2'], $resolution->shownIn(''));
        self::assertSame([], $resolution->notAssigned);
    }

    public function testTheFastestTeamsPerPuzzle(): void
    {
        $times = [
            self::time('c', 'p1', 'slow', 4000, 1),
            self::time('c', 'p1', 'fast', 3000, 2),
            self::time('c', 'p1', 'fast', 3100, 1), // the same team again - its best counts once
            self::time('c', 'p1', 'tie-late', 3500, 3),
            self::time('c', 'p1', 'tie-early', 3500, 1), // equal time: the earlier night first, the place shared
            self::time('c', 'p1', 'unfinished', 2000, 1, StandingScoreStatus::Unfinished),
            self::time('d', 'p1', 'other-division', 1000, 1),
        ];

        $top = LeagueDivisionPuzzles::topTimes($times);

        self::assertSame([[1, 'fast', 3000], [2, 'tie-early', 3500], [2, 'tie-late', 3500]], self::rows($top['c']['p1']));
        self::assertSame([[1, 'other-division', 1000]], self::rows($top['d']['p1']));

        // At most three rows
        $top = LeagueDivisionPuzzles::topTimes([...$times, self::time('c', 'p1', 'fourth', 2900, 4)]);
        self::assertSame([[1, 'fourth', 2900], [2, 'fast', 3000], [3, 'tie-early', 3500]], self::rows($top['c']['p1']));
    }

    public function testATeamTheViewerMayNotSeeIsRankedThenSkipped(): void
    {
        $times = [self::time('c', 'p1', 'a', 3000, 1), self::time('c', 'p1', 'blocked', 3100, 1), self::time('c', 'p1', 'b', 3200, 1), self::time('c', 'p1', 'd', 3300, 1)];

        $top = LeagueDivisionPuzzles::topTimes($times, skipped: ['blocked' => true]);

        // The next moves up, the places stay the league's
        self::assertSame([[1, 'a', 3000], [3, 'b', 3200], [4, 'd', 3300]], self::rows($top['c']['p1']));
    }

    public function testATeamsBestTimeOnEqualTimesIsItsEarlierNight(): void
    {
        $top = LeagueDivisionPuzzles::topTimes([self::time('c', 'p1', 'a', 3000, 5), self::time('c', 'p1', 'b', 3000, 3), self::time('c', 'p1', 'a', 3000, 2)]);

        self::assertSame([[1, 'a', 3000], [1, 'b', 3000]], self::rows($top['c']['p1']));
    }

    private static function time(string $division, string $puzzle, string $team, int $seconds, int $night, StandingScoreStatus $status = StandingScoreStatus::Finished): LeaguePuzzleTime
    {
        return new LeaguePuzzleTime($division, $puzzle, $team, new StandingRoundScore('round', $status, null, $seconds, timeSeconds: $seconds), $night);
    }

    /**
     * @param list<LeaguePuzzleTopTime> $rows
     * @return list<array{int, string, int}>
     */
    private static function rows(array $rows): array
    {
        return array_map(static fn (LeaguePuzzleTopTime $row): array => [$row->place, $row->entrantId, $row->seconds], $rows);
    }
}
