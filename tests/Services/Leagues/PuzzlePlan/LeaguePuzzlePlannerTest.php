<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanner;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanTask;

/**
 * docs/features/leagues/puzzle-plan.md "The algorithm": properties over many drawn leagues. placed() is a checker of its
 * own - it counts copies and repeats from the problem and the answer, never from the planner.
 */
final class LeaguePuzzlePlannerTest extends TestCase
{
    public function testSixPuzzlesThreeCopiesEighteenTeamsSixWeeks(): void
    {
        $problem = self::season(teams: 18, nights: 6, puzzles: 6, copies: 3);
        $plan = LeaguePuzzlePlanner::plan($problem, 1);

        self::assertSame(108, self::placed($problem, $plan));

        foreach ($plan as $nights) {
            self::assertCount(6, array_unique($nights), 'Every team works on every puzzle once.');
        }
    }

    /**
     * Teams ≤ copies × puzzles and nights ≤ puzzles, nothing fixed (some teams away now and then): always complete, and
     * no puzzle used more than once more than another on a night.
     */
    public function testAnEvenLeagueIsAlwaysFullyPlannedAndEven(): void
    {
        $random = new Randomizer(new Xoshiro256StarStar(11));

        for ($trial = 0; $trial < 400; $trial++) {
            $puzzles = $random->getInt(1, 12);
            $copies = $random->getInt(1, 5);
            $teams = $random->getInt(1, min(60, $puzzles * $copies));
            $nights = $random->getInt(1, $puzzles);
            $problem = self::season($teams, $nights, $puzzles, $copies, absentPercent: 15 * $random->getInt(0, 2), random: $random);
            $plan = LeaguePuzzlePlanner::plan($problem, $trial);
            $case = sprintf('trial %d: %d teams, %d nights, %d puzzles x %d', $trial, $teams, $nights, $puzzles, $copies);

            self::assertSame(count($problem->open), self::placed($problem, $plan), $case);

            foreach (array_keys($problem->copies) as $night) {
                $used = array_fill_keys($problem->puzzles, 0);

                foreach ($plan as $ofTeam) {
                    if (isset($ofTeam[$night])) {
                        $used[$ofTeam[$night]]++;
                    }
                }

                self::assertLessThanOrEqual(1, max(0, ...array_values($used)) - min(PHP_INT_MAX, ...array_values($used)), $case . ', ' . $night);
            }
        }
    }

    /**
     * Nights already played stay as they were: the rest of the season is planned around them without a gap.
     */
    public function testNightsAlreadyPlayedAreKeptAndTheRestStillFits(): void
    {
        $random = new Randomizer(new Xoshiro256StarStar(12));

        for ($trial = 0; $trial < 200; $trial++) {
            $puzzles = $random->getInt(2, 12);
            $copies = $random->getInt(1, 5);
            $teams = $random->getInt(1, min(60, $puzzles * $copies));
            $nights = $random->getInt(2, $puzzles);
            $played = $random->getInt(1, $nights - 1);
            $before = LeaguePuzzlePlanner::plan(self::season($teams, $nights, $puzzles, $copies), $trial + 1000);
            $had = [];

            foreach ($before as $team => $ofTeam) {
                for ($night = 0; $night < $played; $night++) {
                    $had[$team][] = $ofTeam['n' . $night];
                }
            }

            $problem = self::season($teams, $nights, $puzzles, $copies, from: $played, had: $had);

            self::assertSame(count($problem->open), self::placed($problem, LeaguePuzzlePlanner::plan($problem, $trial)), 'trial ' . $trial);
        }
    }

    /**
     * More copies than an even night needs, some nights played: the spare copies stay in their boxes all season.
     */
    public function testARunningSeasonStaysEvenWithCopiesToSpare(): void
    {
        $random = new Randomizer(new Xoshiro256StarStar(14));

        for ($trial = 0; $trial < 100; $trial++) {
            $puzzles = $random->getInt(3, 8);
            $perPuzzle = $random->getInt(1, 4);
            $teams = $puzzles * $perPuzzle;
            $played = $random->getInt(1, $puzzles - 1);
            $had = [];

            for ($team = 0; $team < $teams; $team++) {
                for ($night = 0; $night < $played; $night++) {
                    $had['t' . $team][] = 'p' . (($team + $night) % $puzzles);
                }
            }

            $problem = self::season($teams, $puzzles, $puzzles, $perPuzzle + 2, from: $played, had: $had);
            $plan = LeaguePuzzlePlanner::plan($problem, $trial);
            self::assertSame(count($problem->open), self::placed($problem, $plan), 'trial ' . $trial);

            for ($night = $played; $night < $puzzles; $night++) {
                self::assertSame(array_fill(0, $puzzles, $perPuzzle), array_values(array_count_values(array_column($plan, 'n' . $night))), sprintf('trial %d, night %d', $trial, $night));
            }
        }
    }

    /**
     * Small leagues with any copies and any fixed places, possible or not: never worse than trying everything.
     */
    public function testNoPlanLeavesOutMoreThanTheBestPossibleOne(): void
    {
        $random = new Randomizer(new Xoshiro256StarStar(13));
        $short = 0;

        for ($trial = 0; $trial < 250; $trial++) {
            $teams = $random->getInt(2, 4);
            $nights = $random->getInt(2, 3);
            $puzzles = array_map(static fn (int $i): string => 'p' . $i, range(0, $random->getInt(1, 3)));
            $copies = [];
            $taken = [];
            $had = [];
            $open = [];

            for ($night = 0; $night < $nights; $night++) {
                foreach ($puzzles as $puzzle) {
                    $copies['n' . $night][$puzzle] = $random->getInt(0, 2);
                }

                for ($team = 0; $team < $teams; $team++) {
                    if ($random->getInt(0, 9) < 3) {
                        $puzzle = $puzzles[$random->getInt(0, count($puzzles) - 1)];
                        $had['t' . $team][] = $puzzle;
                        $taken['n' . $night][$puzzle] = ($taken['n' . $night][$puzzle] ?? 0) + 1;
                    } else {
                        $open[] = ['team' => 't' . $team, 'night' => 'n' . $night];
                    }
                }
            }

            $problem = new LeaguePuzzlePlanTask($puzzles, $open, $copies, $taken, $had);
            $best = count($open) - self::fewestLeftOut($problem);
            $short += $best < count($open) ? 1 : 0;

            self::assertSame($best, self::placed($problem, LeaguePuzzlePlanner::plan($problem, $trial)), 'trial ' . $trial);
        }

        self::assertGreaterThan(50, $short, 'The trials hold impossible leagues too.');
    }

    /**
     * @return iterable<string, array{int, int, int, int, int}>
     */
    public static function provideImpossibleLeagues(): iterable
    {
        yield 'a team more than the tables hold' => [19, 6, 6, 3, 108];
        yield 'more nights than puzzles' => [18, 8, 6, 3, 108];
        yield 'both, at full size' => [60, 12, 10, 4, 480];
    }

    #[DataProvider('provideImpossibleLeagues')]
    public function testAnImpossibleLeagueGetsAsMuchAsFitsAndTheGapsAreShared(int $teams, int $nights, int $puzzles, int $copies, int $expected): void
    {
        $problem = self::season($teams, $nights, $puzzles, $copies);
        $plan = LeaguePuzzlePlanner::plan($problem, 5);

        self::assertSame($expected, self::placed($problem, $plan));

        $left = [];

        foreach ($problem->open as ['team' => $team, 'night' => $night]) {
            $left[$team] = ($left[$team] ?? 0) + (isset($plan[$team][$night]) ? 0 : 1);
        }

        $share = (count($problem->open) - $expected) / $teams;
        self::assertLessThanOrEqual((int) ceil($share), max(0, ...array_values($left)), 'No team is left out twice while another never is.');
    }

    public function testSixtyTeamsAndTwelveWeeks(): void
    {
        $problem = self::season(teams: 60, nights: 12, puzzles: 12, copies: 5);

        self::assertSame(720, self::placed($problem, LeaguePuzzlePlanner::plan($problem, 2)));
    }

    public function testALateTeamFillsInAroundEveryoneElse(): void
    {
        $season = self::season(teams: 17, nights: 6, puzzles: 6, copies: 3);
        $taken = [];

        foreach (LeaguePuzzlePlanner::plan($season, 3) as $ofTeam) {
            foreach ($ofTeam as $night => $puzzle) {
                $taken[$night][$puzzle] = ($taken[$night][$puzzle] ?? 0) + 1;
            }
        }

        $open = array_map(static fn (int $night): array => ['team' => 'late', 'night' => 'n' . $night], range(0, 5));
        $problem = new LeaguePuzzlePlanTask($season->puzzles, $open, $season->copies, $taken);

        self::assertSame(6, self::placed($problem, LeaguePuzzlePlanner::plan($problem, 4)));
    }

    public function testTheSameSeedGivesTheSamePlanAndAnotherSeedAnother(): void
    {
        $problem = self::season(teams: 18, nights: 6, puzzles: 6, copies: 3);

        self::assertSame(LeaguePuzzlePlanner::plan($problem, 7), LeaguePuzzlePlanner::plan($problem, 7));
        self::assertNotSame(LeaguePuzzlePlanner::plan($problem, 7), LeaguePuzzlePlanner::plan($problem, 8));
    }

    public function testNothingToPlan(): void
    {
        self::assertSame([], LeaguePuzzlePlanner::plan(new LeaguePuzzlePlanTask([], [], []), 1));
        self::assertSame([], LeaguePuzzlePlanner::plan(new LeaguePuzzlePlanTask([], [['team' => 't0', 'night' => 'n0']], []), 1));
        self::assertSame([], LeaguePuzzlePlanner::plan(new LeaguePuzzlePlanTask(['p0'], [['team' => 't0', 'night' => 'n0']], ['n0' => ['p0' => 0]]), 1));
    }

    /**
     * @param array<string, list<string>> $had
     */
    private static function season(int $teams, int $nights, int $puzzles, int $copies, int $from = 0, array $had = [], int $absentPercent = 0, null|Randomizer $random = null): LeaguePuzzlePlanTask
    {
        $ids = array_map(static fn (int $i): string => 'p' . $i, range(0, $puzzles - 1));
        $open = [];
        $onNight = [];

        for ($night = $from; $night < $nights; $night++) {
            $onNight['n' . $night] = array_fill_keys($ids, $copies);

            for ($team = 0; $team < $teams; $team++) {
                if ($random === null || $random->getInt(1, 100) > $absentPercent) {
                    $open[] = ['team' => 't' . $team, 'night' => 'n' . $night];
                }
            }
        }

        return new LeaguePuzzlePlanTask($ids, $open, $onNight, [], $had);
    }

    /**
     * How many open places got a puzzle - after checking that each was open, no team repeats a puzzle and no night uses
     * more copies than it has.
     *
     * @param array<string, array<string, string>> $plan
     */
    private static function placed(LeaguePuzzlePlanTask $problem, array $plan): int
    {
        $open = [];

        foreach ($problem->open as ['team' => $team, 'night' => $night]) {
            $open[$team . '|' . $night] = true;
        }

        $used = $problem->taken;
        $placed = 0;

        foreach ($plan as $team => $ofTeam) {
            $had = $problem->had[$team] ?? [];

            foreach ($ofTeam as $night => $puzzle) {
                self::assertArrayHasKey($team . '|' . $night, $open, 'Only open places are planned.');
                self::assertNotContains($puzzle, $had, 'A team never gets a puzzle twice.');
                $had[] = $puzzle;
                $used[$night][$puzzle] = ($used[$night][$puzzle] ?? 0) + 1;
                self::assertLessThanOrEqual($problem->copies[$night][$puzzle], $used[$night][$puzzle], 'Never more teams than copies.');
                $placed++;
            }
        }

        return $placed;
    }

    private static function fewestLeftOut(LeaguePuzzlePlanTask $problem): int
    {
        $best = count($problem->open);
        $had = [];
        $used = [];

        foreach ($problem->had as $team => $puzzles) {
            foreach ($puzzles as $puzzle) {
                $had[$team . '|' . $puzzle] = true;
            }
        }

        foreach ($problem->taken as $night => $puzzles) {
            foreach ($puzzles as $puzzle => $count) {
                $used[$night . '|' . $puzzle] = $count;
            }
        }

        return self::fewestLeftOutFrom($problem, 0, $had, $used, 0, $best);
    }

    /**
     * @param array<string, true> $had "team|puzzle"
     * @param array<string, int> $used "night|puzzle"
     */
    private static function fewestLeftOutFrom(LeaguePuzzlePlanTask $problem, int $place, array $had, array $used, int $left, int $best): int
    {
        if ($left >= $best || $place === count($problem->open)) {
            return min($left, $best);
        }

        ['team' => $team, 'night' => $night] = $problem->open[$place];

        foreach ($problem->puzzles as $puzzle) {
            $inUse = $used[$night . '|' . $puzzle] ?? 0;

            if (!isset($had[$team . '|' . $puzzle]) && $inUse < $problem->copies[$night][$puzzle]) {
                $best = self::fewestLeftOutFrom($problem, $place + 1, [...$had, $team . '|' . $puzzle => true], [...$used, $night . '|' . $puzzle => $inUse + 1], $left, $best);
            }
        }

        return self::fewestLeftOutFrom($problem, $place + 1, $had, $used, $left + 1, $best);
    }
}
