<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\PuzzlesSorter;
use SpeedPuzzling\Web\Value\PuzzleNames;

final class PuzzlesSorterTest extends TestCase
{
    public function testSortByUnboxedPutsUnboxedAttemptsFirst(): void
    {
        $sorter = new PuzzlesSorter();

        $fasterNotUnboxed = self::createSolver('time-1', 'player-1', time: 1500, unboxed: false);
        $slowerUnboxed = self::createSolver('time-2', 'player-1', time: 2000, unboxed: true);
        $slowestUnboxed = self::createSolver('time-3', 'player-1', time: 2500, unboxed: true);

        $sorted = $sorter->sortByUnboxed([$fasterNotUnboxed, $slowestUnboxed, $slowerUnboxed]);

        self::assertSame(['time-2', 'time-3', 'time-1'], array_map(
            static fn (PuzzleSolver $solver): string => $solver->timeId,
            $sorted,
        ));
    }

    public function testUnboxedAttemptLeadsPlayerGroupEvenWhenSlowerAttemptExists(): void
    {
        $sorter = new PuzzlesSorter();

        // player-1 has a faster non-unboxed time and a slower unboxed one
        $fasterNotUnboxed = self::createSolver('time-1', 'player-1', time: 1500, unboxed: false);
        $slowerUnboxed = self::createSolver('time-2', 'player-1', time: 2000, unboxed: true);
        // player-2 has only a non-unboxed time
        $otherPlayer = self::createSolver('time-3', 'player-2', time: 1800, unboxed: false);

        $grouped = $sorter->groupPlayers($sorter->sortByUnboxed([$fasterNotUnboxed, $slowerUnboxed, $otherPlayer]));
        $grouped = $sorter->filterOutNonUnboxedGrouped($grouped);

        self::assertCount(1, $grouped);
        self::assertSame('time-2', $grouped['player-1'][0]->timeId);
    }

    public function testMakeUnboxedFirstMovesBestUnboxedToHead(): void
    {
        $sorter = new PuzzlesSorter();

        // Already sorted by fastest - unboxed is not the fastest
        $sorted = $sorter->makeUnboxedFirst([
            self::createSolvedPuzzle('time-1', time: 1500, unboxed: false),
            self::createSolvedPuzzle('time-2', time: 2000, unboxed: true),
            self::createSolvedPuzzle('time-3', time: 2500, unboxed: true),
        ]);

        self::assertSame(['time-2', 'time-1', 'time-3'], array_map(
            static fn (SolvedPuzzle $puzzle): string => $puzzle->timeId,
            $sorted,
        ));
    }

    public function testSortGroupedByFastestWithOnlyUnboxedLeadsGroupsWithUnboxedAttempt(): void
    {
        $sorter = new PuzzlesSorter();

        $grouped = $sorter->sortGroupedByFastest(
            [
                'puzzle-1' => [
                    self::createSolvedPuzzle('time-1', time: 1500, unboxed: false),
                    self::createSolvedPuzzle('time-2', time: 2000, unboxed: true),
                ],
            ],
            onlyFirstTries: false,
            onlyUnboxed: true,
        );

        self::assertSame('time-2', $grouped[0][0]->timeId);
    }

    public function testSortByDifficultyPutsUnratedPuzzlesLastInBothDirections(): void
    {
        $sorter = new PuzzlesSorter();
        $scores = ['easy' => 0.8, 'hard' => 1.3, 'average' => 1.0];
        $times = [
            self::createSolvedPuzzle('unrated', time: 900, puzzleId: 'unrated'),
            self::createSolvedPuzzle('hard', time: 3000, puzzleId: 'hard'),
            self::createSolvedPuzzle('easy', time: 1000, puzzleId: 'easy'),
            self::createSolvedPuzzle('average', time: 2000, puzzleId: 'average'),
        ];

        self::assertSame(['easy', 'average', 'hard', 'unrated'], self::timeIds($sorter->sortByDifficulty($times, $scores, hardestFirst: false)));
        self::assertSame(['hard', 'average', 'easy', 'unrated'], self::timeIds($sorter->sortByDifficulty($times, $scores, hardestFirst: true)));
    }

    public function testSortByDifficultyOrdersEquallyDifficultResultsFastestFirst(): void
    {
        $sorter = new PuzzlesSorter();
        $scores = ['puzzle-a' => 1.1, 'puzzle-b' => 1.1];
        $times = [
            self::createSolvedPuzzle('slow-a', time: 3000, puzzleId: 'puzzle-a', teamId: 'team-1'),
            self::createSolvedPuzzle('unrated-slow', time: 5000, puzzleId: 'unrated'),
            self::createSolvedPuzzle('fast-b', time: 1000, puzzleId: 'puzzle-b', teamId: 'team-2'),
            self::createSolvedPuzzle('unrated-fast', time: 4000, puzzleId: 'unrated'),
            self::createSolvedPuzzle('mid-a', time: 2000, puzzleId: 'puzzle-a', teamId: 'team-3'),
        ];

        self::assertSame(
            ['fast-b', 'mid-a', 'slow-a', 'unrated-fast', 'unrated-slow'],
            self::timeIds($sorter->sortByDifficulty($times, $scores, hardestFirst: true)),
        );
    }

    public function testSortGroupedByDifficultyOrdersPuzzleGroupsByScore(): void
    {
        $sorter = new PuzzlesSorter();
        $scores = ['easy' => 0.8, 'hard' => 1.3];
        $grouped = [
            'unrated' => [self::createSolvedPuzzle('unrated', time: 900, puzzleId: 'unrated')],
            'easy' => [
                self::createSolvedPuzzle('easy-slow', time: 1500, puzzleId: 'easy'),
                self::createSolvedPuzzle('easy-fast', time: 1200, puzzleId: 'easy'),
            ],
            'hard' => [self::createSolvedPuzzle('hard', time: 3000, puzzleId: 'hard')],
        ];

        $easiest = $sorter->sortGroupedByDifficulty($grouped, $scores, hardestFirst: false, onlyFirstTries: false);
        self::assertSame(['easy-fast', 'hard', 'unrated'], self::groupHeads($easiest));
        self::assertSame(['easy-fast', 'easy-slow'], self::timeIds($easiest[0]), 'Fastest first within a puzzle');

        $hardest = $sorter->sortGroupedByDifficulty($grouped, $scores, hardestFirst: true, onlyFirstTries: false);
        self::assertSame(['hard', 'easy-fast', 'unrated'], self::groupHeads($hardest));
    }

    public function testSortGroupedByDifficultyKeepsTheFirstTryOrUnboxedHead(): void
    {
        $sorter = new PuzzlesSorter();
        $grouped = [
            'puzzle-1' => [
                self::createSolvedPuzzle('fast', time: 1200),
                self::createSolvedPuzzle('first-try', time: 1800, firstAttempt: true),
                self::createSolvedPuzzle('unboxed', time: 1500, unboxed: true),
            ],
        ];

        $firstTries = $sorter->sortGroupedByDifficulty($grouped, ['puzzle-1' => 1.0], hardestFirst: false, onlyFirstTries: true);
        self::assertSame('first-try', $firstTries[0][0]->timeId);

        $unboxed = $sorter->sortGroupedByDifficulty($grouped, ['puzzle-1' => 1.0], hardestFirst: false, onlyFirstTries: false, onlyUnboxed: true);
        self::assertSame('unboxed', $unboxed[0][0]->timeId);
    }

    public function testSortGroupedByDifficultyOrdersEquallyDifficultPuzzlesByFastestHead(): void
    {
        $sorter = new PuzzlesSorter();
        $grouped = [
            'slower' => [self::createSolvedPuzzle('slower', time: 2000, puzzleId: 'slower')],
            'faster' => [self::createSolvedPuzzle('faster', time: 1000, puzzleId: 'faster')],
        ];

        $sorted = $sorter->sortGroupedByDifficulty($grouped, ['slower' => 1.2, 'faster' => 1.2], hardestFirst: true, onlyFirstTries: false);

        self::assertSame(['faster', 'slower'], self::groupHeads($sorted));
    }

    public function testPairRowsUnderTheFirstTryFilterAreLedAndPlacedByTheFirstTry(): void
    {
        $sorter = new PuzzlesSorter();

        // Already in the list's order (fastest first): pair A's retry beats its first try, pair B has only a first try
        $sorted = [
            self::createSolvedPuzzle('a-retry', 1000, teamId: 'pair-a'),
            self::createSolvedPuzzle('a-other-puzzle', 1500, puzzleId: 'puzzle-2', teamId: 'pair-a'),
            self::createSolvedPuzzle('b-first', 1800, firstAttempt: true, teamId: 'pair-b'),
            self::createSolvedPuzzle('a-first', 2000, firstAttempt: true, teamId: 'pair-a'),
        ];

        self::assertSame(['a-retry', 'a-other-puzzle', 'b-first'], self::groupHeads($sorter->groupPuzzlesByTeam($sorted)));

        $grouped = $sorter->groupPuzzlesByTeam($sorted, onlyFirstTries: true);

        self::assertSame(['b-first', 'a-first'], self::groupHeads($grouped));
        // The retry stays in its row (the attempts count), behind the first try
        self::assertSame(['a-first', 'a-retry'], self::timeIds($grouped['puzzle-1|pair-a']));
    }

    public function testBothFiltersNeedOneAttemptThatIsBoth(): void
    {
        $sorter = new PuzzlesSorter();

        $sorted = [
            self::createSolvedPuzzle('a-unboxed-retry', 1000, unboxed: true, teamId: 'pair-a'),
            self::createSolvedPuzzle('b-both', 1200, unboxed: true, firstAttempt: true, teamId: 'pair-b'),
            self::createSolvedPuzzle('a-boxed-first', 2000, firstAttempt: true, teamId: 'pair-a'),
        ];

        self::assertSame(['b-both'], self::groupHeads($sorter->groupPuzzlesByTeam($sorted, onlyFirstTries: true, onlyUnboxed: true)));

        $solo = [
            'puzzle-1' => [self::createSolvedPuzzle('unboxed-retry', 1000, unboxed: true), self::createSolvedPuzzle('boxed-first', 2000, firstAttempt: true)],
            'puzzle-2' => [self::createSolvedPuzzle('both', 1500, unboxed: true, puzzleId: 'puzzle-2', firstAttempt: true)],
        ];

        self::assertSame(['both'], self::groupHeads($sorter->filterGroupedByAttempt($solo, onlyFirstTries: true, onlyUnboxed: true)));
        self::assertSame(['unboxed-retry', 'both'], self::groupHeads($sorter->filterGroupedByAttempt($solo, onlyFirstTries: false, onlyUnboxed: true)));
    }

    /**
     * A finish date is a day: three puzzles logged one after another that evening stand in the order they were logged
     */
    public function testNewestAndOldestPutTheResultsOfOneDayInTheOrderTheyWereLogged(): void
    {
        $sorter = new PuzzlesSorter();
        $times = [
            'first' => self::createSolvedPuzzle('first', time: 300, puzzleId: 'a', finishedAt: '2026-05-04', trackedAt: '2026-05-04 21:36:00'),
            'second' => self::createSolvedPuzzle('second', time: 500, puzzleId: 'b', finishedAt: '2026-05-04', trackedAt: '2026-05-04 21:40:00'),
            // Without a date it belongs to the day it was logged, in its turn
            'third' => self::createSolvedPuzzle('third', time: 400, puzzleId: 'c', finishedAt: null, trackedAt: '2026-05-04 21:42:00'),
            'fourth' => self::createSolvedPuzzle('fourth', time: 600, puzzleId: 'd', finishedAt: '2026-05-04', trackedAt: '2026-05-04 21:45:00'),
            // The day comes before the logging: an older solve added later, a newer one added before
            'day-before' => self::createSolvedPuzzle('day-before', time: 200, puzzleId: 'e', finishedAt: '2026-05-03', trackedAt: '2026-05-06 08:00:00'),
            'day-after' => self::createSolvedPuzzle('day-after', time: 900, puzzleId: 'f', finishedAt: '2026-05-05', trackedAt: '2026-05-05 07:00:00'),
        ];
        $newest = ['day-after', 'fourth', 'third', 'second', 'first', 'day-before'];

        foreach ([$times, array_reverse($times)] as $given) {
            self::assertSame($newest, self::timeIds($sorter->sortByNewest($given)));
            self::assertSame(array_reverse($newest), self::timeIds($sorter->sortByOldest($given)));

            $groups = array_map(static fn (SolvedPuzzle $time): array => [$time], $given);
            self::assertSame($newest, self::groupHeads($sorter->sortGroupedByNewest($groups, onlyFirstTries: false)));
            self::assertSame(array_reverse($newest), self::groupHeads($sorter->sortGroupedByOldest($groups, onlyFirstTries: false)));
        }
    }

    public function testResultsLoggedAtOneMomentGoByTheirIdHoweverTheyCameIn(): void
    {
        $sorter = new PuzzlesSorter();
        $times = [
            self::createSolvedPuzzle('time-2', time: 300, puzzleId: 'b'),
            self::createSolvedPuzzle('time-3', time: 200, puzzleId: 'c'),
            self::createSolvedPuzzle('time-1', time: 100, puzzleId: 'a'),
        ];

        foreach ([$times, array_reverse($times)] as $given) {
            self::assertSame(['time-3', 'time-2', 'time-1'], self::timeIds($sorter->sortByNewest($given)));
            self::assertSame(['time-1', 'time-2', 'time-3'], self::timeIds($sorter->sortByOldest($given)));
        }
    }

    public function testPuzzlesOfOneDayGoByTheirLatestResultOrByTheirFirstTryUnderThatFilter(): void
    {
        $sorter = new PuzzlesSorter();
        // One day: the first tries of both puzzles, "a" before "b", then "a" once more
        $firstOfA = self::createSolvedPuzzle('a-first', time: 900, puzzleId: 'a', firstAttempt: true, finishedAt: '2026-05-04', trackedAt: '2026-05-04 10:00:00');
        $firstOfB = self::createSolvedPuzzle('b-first', time: 800, puzzleId: 'b', firstAttempt: true, finishedAt: '2026-05-04', trackedAt: '2026-05-04 11:00:00');
        $againA = self::createSolvedPuzzle('a-again', time: 700, puzzleId: 'a', finishedAt: '2026-05-04', trackedAt: '2026-05-04 12:00:00');

        foreach ([['a' => [$firstOfA, $againA], 'b' => [$firstOfB]], ['b' => [$firstOfB], 'a' => [$againA, $firstOfA]]] as $groups) {
            $newest = $sorter->sortGroupedByNewest($groups, onlyFirstTries: false);
            self::assertSame(['a-again', 'b-first'], self::groupHeads($newest));
            self::assertSame(['a-again', 'a-first'], self::timeIds($newest[0]), 'Within a puzzle too');
            self::assertSame(['b-first', 'a-again'], self::groupHeads($sorter->sortGroupedByOldest($groups, onlyFirstTries: false)));

            self::assertSame(['b-first', 'a-first'], self::groupHeads($sorter->sortGroupedByNewest($groups, onlyFirstTries: true)));
            self::assertSame(['a-first', 'b-first'], self::groupHeads($sorter->sortGroupedByOldest($groups, onlyFirstTries: true)));
        }
    }

    /**
     * @param array<SolvedPuzzle> $solvedPuzzles
     * @return list<string>
     */
    private static function timeIds(array $solvedPuzzles): array
    {
        return array_values(array_map(static fn (SolvedPuzzle $puzzle): string => $puzzle->timeId, $solvedPuzzles));
    }

    /**
     * @param array<array<SolvedPuzzle>> $grouped
     * @return list<string>
     */
    private static function groupHeads(array $grouped): array
    {
        return array_values(array_map(static function (array $group): string {
            $head = reset($group);
            self::assertInstanceOf(SolvedPuzzle::class, $head);

            return $head->timeId;
        }, $grouped));
    }

    private static function createSolvedPuzzle(
        string $timeId,
        int $time,
        bool $unboxed = false,
        string $puzzleId = 'puzzle-1',
        bool $firstAttempt = false,
        null|string $teamId = null,
        null|string $finishedAt = '2026-01-01 12:00:00',
        string $trackedAt = '2026-01-01 12:00:00',
    ): SolvedPuzzle {
        return new SolvedPuzzle(
            timeId: $timeId,
            playerId: 'player-1',
            playerName: 'player-1',
            playerCode: 'PLAYER-1',
            playerCountry: null,
            puzzleId: $puzzleId,
            puzzleName: $puzzleId,
            puzzleAlternativeNames: new PuzzleNames(),
            manufacturerName: 'Manufacturer',
            piecesCount: 500,
            time: $time,
            puzzleImage: null,
            puzzleImageRatio: null,
            comment: null,
            trackedAt: new DateTimeImmutable($trackedAt),
            finishedPuzzlePhoto: null,
            teamId: $teamId,
            players: null,
            solvedTimes: 1,
            puzzleIdentificationNumber: null,
            finishedAt: $finishedAt !== null ? new DateTimeImmutable($finishedAt) : null,
            firstAttempt: $firstAttempt,
            unboxed: $unboxed,
            isPrivate: false,
            competitionId: null,
            competitionShortcut: null,
            competitionName: null,
            competitionSlug: null,
        );
    }

    private static function createSolver(string $timeId, string $playerId, int $time, bool $unboxed): PuzzleSolver
    {
        return new PuzzleSolver(
            timeId: $timeId,
            puzzleId: 'puzzle-1',
            playerId: $playerId,
            playerName: $playerId,
            playerCode: strtoupper($playerId),
            playerCountry: null,
            time: $time,
            finishedAt: new DateTimeImmutable('2026-01-01 12:00:00'),
            trackedAt: new DateTimeImmutable('2026-01-01 12:00:00'),
            firstAttempt: false,
            unboxed: $unboxed,
            isPrivate: false,
            competitionId: null,
            competitionShortcut: null,
            competitionName: null,
            competitionSlug: null,
        );
    }
}
