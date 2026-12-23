<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\PersonalBests;
use SpeedPuzzling\Web\Value\PuzzleNames;

final class PersonalBestsTest extends TestCase
{
    /**
     * @param list<SolvedPuzzle> $attempts
     * @param list<string> $expected
     */
    #[DataProvider('provideAttempts')]
    public function testOnlyATimeThatBeatAnEarlierOneIsAPersonalBest(array $attempts, array $expected): void
    {
        $bests = new PersonalBests($attempts);

        self::assertSame($expected, array_values(array_map(
            static fn (SolvedPuzzle $attempt): string => $attempt->timeId,
            array_filter($attempts, $bests->includes(...)),
        )));
    }

    /**
     * @return iterable<string, array{list<SolvedPuzzle>, list<string>}>
     */
    public static function provideAttempts(): iterable
    {
        yield 'faster than before' => [[self::solved('old', 100, day: 1), self::solved('new', 90, day: 2)], ['new']];
        yield 'the only time beats nothing' => [[self::solved('one', 100, day: 1)], []];
        yield 'the first time was the fastest' => [[self::solved('old', 90, day: 1), self::solved('new', 100, day: 2)], []];
        yield 'beaten since' => [[self::solved('a', 100, day: 1), self::solved('b', 90, day: 2), self::solved('c', 80, day: 3)], ['c']];
        yield 'still the best after a slower one' => [[self::solved('a', 100, day: 1), self::solved('b', 80, day: 2), self::solved('c', 90, day: 3)], ['b']];
        yield 'the same time again' => [[self::solved('a', 90, day: 1), self::solved('b', 90, day: 2)], []];
        yield 'a time that needs verification is none' => [[self::solved('a', 100, day: 1), self::solved('b', 50, day: 2, suspicious: true)], []];
        yield 'and is compared with nothing' => [[self::solved('a', 50, day: 1, suspicious: true), self::solved('b', 100, day: 2)], []];
        yield 'nor takes a best away' => [[self::solved('a', 100, day: 1), self::solved('b', 90, day: 2), self::solved('c', 50, day: 3, suspicious: true)], ['b']];
        yield 'without a time' => [[self::solved('a', null, day: 1), self::solved('b', 100, day: 2), self::solved('c', null, day: 3)], []];
        yield 'called the first try beside an earlier time' => [[self::solved('a', 100, day: 1), self::solved('b', 90, day: 2, firstTry: true)], []];
        yield 'another puzzle' => [[self::solved('a', 100, day: 1), self::solved('b', 90, day: 2, puzzle: 'other')], []];
        yield 'another pair' => [[self::solved('a', 100, day: 1, team: 'one'), self::solved('b', 90, day: 2, team: 'two')], []];
        yield 'the same pair' => [[self::solved('a', 100, day: 1, team: 'one'), self::solved('b', 90, day: 2, team: 'one')], ['b']];
        yield 'a pair against the solo time' => [[self::solved('a', 100, day: 1), self::solved('b', 90, day: 2, team: 'one')], []];
    }

    private static function solved(string $timeId, null|int $time, int $day, string $puzzle = 'puzzle', null|string $team = null, bool $suspicious = false, bool $firstTry = false): SolvedPuzzle
    {
        return new SolvedPuzzle(
            timeId: $timeId,
            playerId: 'player',
            playerName: null,
            playerCode: 'player',
            playerCountry: null,
            puzzleId: $puzzle,
            puzzleName: $puzzle,
            puzzleAlternativeNames: new PuzzleNames(),
            manufacturerName: 'Brand',
            piecesCount: 500,
            time: $time,
            puzzleImage: null,
            puzzleImageRatio: null,
            comment: null,
            // Tracked all at once: the day it was solved decides
            trackedAt: new DateTimeImmutable('2026-06-01'),
            finishedPuzzlePhoto: null,
            teamId: $team,
            players: $team === null ? null : [],
            solvedTimes: 1,
            puzzleIdentificationNumber: null,
            finishedAt: new DateTimeImmutable('2026-05-0' . $day),
            firstAttempt: $firstTry,
            unboxed: false,
            isPrivate: false,
            competitionId: null,
            competitionShortcut: null,
            competitionName: null,
            competitionSlug: null,
            suspicious: $suspicious,
        );
    }
}
