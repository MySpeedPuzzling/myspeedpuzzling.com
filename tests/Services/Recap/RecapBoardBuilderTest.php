<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Recap;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\RecapBoardColumn;
use SpeedPuzzling\Web\Results\RecapBoardPerson;
use SpeedPuzzling\Web\Services\Recap\RecapBoardBuilder;
use SpeedPuzzling\Web\Value\Puzzler;

final class RecapBoardBuilderTest extends TestCase
{
    public function testThePlaceCountsOneBestTimePerPlayerAndNobodyPrivate(): void
    {
        $board = RecapBoardBuilder::build([
            self::time('fast', 1000),
            self::time('fast', 900),
            self::time('hidden', 950, private: true),
            self::time('zero', 0),
            self::time('me', 1500),
            self::time('me', 1300),
            self::time('slow', 2000),
        ], 'me', ['fast', 'hidden', 'nobody']);

        self::assertNotNull($board);
        self::assertSame([2, 3, 1300, 1, 400], [$board->rank, $board->total, $board->seconds, $board->slowerPlayers, $board->secondsToNextPlace]);
        self::assertSame(['fast', 'me'], array_map(static fn (RecapBoardPerson $person): string => $person->playerId, $board->people));
        self::assertNull($board->field, 'Three players are a row of dots, not a chart');
    }

    public function testAPrivatePlayerStillHasTheirOwnPlace(): void
    {
        $board = RecapBoardBuilder::build([self::time('me', 1300, private: true)], 'me', []);

        self::assertNotNull($board);
        self::assertTrue($board->isFirstEver());
        self::assertNull($board->secondsToNextPlace);
    }

    public function testTiesShareThePlace(): void
    {
        $board = RecapBoardBuilder::build([self::time('a', 900), self::time('b', 1300), self::time('me', 1300)], 'me', []);

        self::assertNotNull($board);
        self::assertSame([2, 0], [$board->rank, $board->slowerPlayers]);
    }

    public function testAPairStandsAmongPairsWithOneBestTimeEach(): void
    {
        $board = RecapBoardBuilder::buildForGroup([
            self::group('a1', 'team-a', 1000),
            self::group('a2', 'team-a', 900),
            self::group('own-best', 'own', 1100),
            self::group('own-now', 'own', 1200),
            self::group('no-team-1', null, 1300),
            self::group('no-team-2', null, 1400),
            self::group('relax', 'team-c', null),
            self::group('all-private', 'team-p', 800, [true, true]),
            self::group('one-private', 'team-q', 1500, [true, false]),
        ], 'own-now', 'me');

        self::assertNotNull($board);
        self::assertSame([2, 5, 1100, 200], [$board->rank, $board->total, $board->seconds, $board->secondsToNextPlace]);
        self::assertSame([], $board->people);

        // Waiting for verification, so not among them
        self::assertNull(RecapBoardBuilder::buildForGroup([self::group('a1', 'team-a', 1000)], 'own-now', 'me'));
    }

    /**
     * @param list<bool> $private one person each
     */
    private static function group(string $timeId, null|string $teamId, null|int $time, array $private = [false, false]): PuzzleSolversGroup
    {
        $players = array_map(static fn (bool $isPrivate, int $index): Puzzler => new Puzzler($timeId . '-' . $index, null, null, null, $isPrivate), $private, array_keys($private));

        return new PuzzleSolversGroup($timeId, null, $teamId, $time, $players, null, new DateTimeImmutable('2026-12-01'), true, false, null, null, null, null);
    }

    public function testTheSmallPictureHasEverybodyInExactlyOneColumn(): void
    {
        foreach ([5, 38, 401] as $players) {
            foreach ([0, 1] as $spread) {
                $times = array_map(static fn (int $i): int => 1000 + $i * 37 * $spread, range(0, $players - 1));
                $columns = RecapBoardBuilder::columns($times, $times[2]);

                self::assertCount(RecapBoardBuilder::COLUMNS, $columns);
                self::assertSame($players, array_sum(array_map(static fn (RecapBoardColumn $column): int => $column->players, $columns)));
                self::assertCount(1, array_filter($columns, static fn (RecapBoardColumn $column): bool => $column->hasPlayer));
            }
        }
    }

    public function testOnlyTheClosestFollowedPeopleAreListed(): void
    {
        $times = [self::time('me', 5000)];
        $followed = [];

        for ($i = 1; $i <= 20; $i++) {
            $times[] = self::time('p' . $i, 5000 + $i * 100);
            $followed[] = 'p' . $i;
        }

        $board = RecapBoardBuilder::build($times, 'me', $followed);

        self::assertNotNull($board);
        self::assertCount(RecapBoardBuilder::MAX_PEOPLE, $board->people);
        self::assertSame(['me', 'p1', 'p2'], array_slice(array_map(static fn (RecapBoardPerson $person): string => $person->playerId, $board->people), 0, 3));
    }

    public function testNoBoardWithoutATimeOfThePlayer(): void
    {
        self::assertNull(RecapBoardBuilder::build([self::time('a', 900)], 'me', []));
    }

    private static function time(string $playerId, int $seconds, bool $private = false): PuzzleSolver
    {
        return new PuzzleSolver(
            timeId: 'time-' . $playerId . '-' . $seconds,
            puzzleId: 'puzzle',
            playerId: $playerId,
            playerName: $playerId,
            playerCode: $playerId,
            playerCountry: null,
            time: $seconds,
            finishedAt: null,
            trackedAt: new DateTimeImmutable('2026-12-16 10:00:00'),
            firstAttempt: false,
            unboxed: false,
            isPrivate: $private,
            competitionId: null,
            competitionShortcut: null,
            competitionName: null,
            competitionSlug: null,
        );
    }
}
