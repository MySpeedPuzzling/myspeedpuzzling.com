<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PuzzleResultAttempt;
use SpeedPuzzling\Web\Results\PuzzleResultDetail;
use SpeedPuzzling\Web\Results\PuzzleResultHeadline;
use SpeedPuzzling\Web\Results\PuzzleResultStanding;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzleResultSentenceKind;

final class PuzzleResultHeadlineTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, bool, float}>
     */
    public static function provideShares(): iterable
    {
        yield 'faster half' => [98, 1891, true, 5.2];
        yield 'the fastest' => [1, 35, true, 2.9];
        yield 'exactly the middle' => [5, 10, true, 50.0];
        yield 'just behind the middle' => [6, 10, true, 60.0];
        yield 'slower half' => [1204, 1391, true, 86.6];
        yield 'the last' => [38, 38, true, 100.0];
        yield 'too few for a share' => [1, 9, false, 11.1];
        yield 'alone' => [1, 1, false, 100.0];
    }

    #[DataProvider('provideShares')]
    public function testTheShareAndItsLineForEveryPlaceFromTenPlacesOn(int $rank, int $total, bool $shown, float $dot): void
    {
        $headline = $this->headline([2400], new PuzzleResultStanding($rank, $total, 2400, $rank === 1 ? 2400 : 1800, $rank === 1 ? null : 2300, 3000, $rank === 1 ? null : $rank - 1));

        self::assertSame($shown, $headline->showsShare);
        self::assertSame($dot, $headline->dotPosition);
    }

    public function testBothGaps(): void
    {
        // Two players share place 3: the place above is theirs, not one less
        $headline = $this->headline([2400], new PuzzleResultStanding(5, 38, 2400, 1800, 2336, 3000, 3));

        self::assertSame(64, $headline->gapToAbove);
        self::assertSame(3, $headline->placeAbove);
        self::assertSame(600, $headline->gapToFastest);
    }

    public function testTheFastestIsNotSaidTwiceAndTheSlowerHalfReadsItToo(): void
    {
        $second = $this->headline([2400], new PuzzleResultStanding(2, 38, 2400, 1800, 1800, 3000, 1));
        self::assertSame(600, $second->gapToAbove);
        self::assertNull($second->gapToFastest);

        $slower = $this->headline([2400], new PuzzleResultStanding(34, 38, 2400, 1800, 2355, 2000, 33));
        self::assertSame(45, $slower->gapToAbove);
        self::assertSame(600, $slower->gapToFastest);

        $first = $this->headline([2400], new PuzzleResultStanding(1, 38, 2400, 2400, null, 3000, null));
        self::assertNull($first->gapToAbove);
        self::assertNull($first->gapToFastest);
    }

    /**
     * Times are newest first, a minus marks one that waits for verification
     *
     * @return iterable<string, array{list<int>, null|int, int, null|PuzzleResultSentenceKind, null|int}>
     */
    public static function provideSentences(): iterable
    {
        yield 'better than the first time' => [[2500, 2400, 3000], 2700, 38, PuzzleResultSentenceKind::FasterThanFirst, 600];
        yield 'the first time is still the best' => [[2500, 2400], 2700, 38, null, null];
        yield 'one time, faster than the median' => [[2400], 2700, 38, PuzzleResultSentenceKind::FasterThanMedian, 300];
        yield 'one time, slower than the median' => [[2400], 2000, 38, PuzzleResultSentenceKind::FirstTime, null];
        yield 'one time, as fast as the median' => [[2400], 2400, 38, PuzzleResultSentenceKind::FirstTime, null];
        yield 'one time, too few for a median' => [[2400], 2700, 9, PuzzleResultSentenceKind::FirstTime, null];
        yield 'one time, no place' => [[2400], null, 0, PuzzleResultSentenceKind::FirstTime, null];
        yield 'a waiting first time is not compared with' => [[2400, -9000], 2000, 38, null, null];
        yield 'nor is a waiting newest one' => [[-600, 2400, 3000], 2700, 38, PuzzleResultSentenceKind::FasterThanFirst, 600];
        yield 'only a waiting time' => [[-600], null, 0, null, null];
        yield 'no time at all' => [[], null, 0, null, null];
    }

    /**
     * @param list<int> $times
     */
    #[DataProvider('provideSentences')]
    public function testTheSentenceOnlyEncourages(array $times, null|int $median, int $total, null|PuzzleResultSentenceKind $kind, null|int $seconds): void
    {
        $headline = $this->headline($times, $median === null ? null : new PuzzleResultStanding(4, $total, 2400, 1800, 2300, $median, 3));

        self::assertSame($kind, $headline->sentence);
        self::assertSame($seconds, $headline->sentenceSeconds);
    }

    /**
     * @param list<int> $times newest first
     */
    private function headline(array $times, null|PuzzleResultStanding $standing): PuzzleResultHeadline
    {
        $attempts = [];

        foreach ($times as $index => $time) {
            $attempts[] = new PuzzleResultAttempt(
                timeId: 'time-' . $index,
                trackedByPlayerId: 'player',
                time: abs($time),
                finishedAt: null,
                trackedAt: new DateTimeImmutable('2026-12-01'),
                firstAttempt: false,
                unboxed: false,
                suspicious: $time < 0,
                comment: null,
                finishedPuzzlePhoto: null,
                competitionId: null,
                competitionShortcut: null,
                competitionName: null,
                competitionSlug: null,
                competitionSeriesName: null,
                competitionSeriesShortcut: null,
                competitionSeriesSlug: null,
            );
        }

        $best = null;

        foreach ($attempts as $attempt) {
            if (!$attempt->suspicious && ($best === null || $attempt->time < $best->time)) {
                $best = $attempt;
            }
        }

        return (new PuzzleResultDetail(
            focusTimeId: 'time-0',
            puzzleId: 'puzzle',
            puzzleName: 'Puzzle',
            puzzleImage: null,
            puzzleImageRatio: null,
            piecesCount: 500,
            manufacturerName: 'Brand',
            puzzlingType: 'solo',
            player: new Puzzler(playerId: 'player', playerName: 'Player', playerCode: 'player', playerCountry: null, isPrivate: false),
            teamId: null,
            teamName: null,
            players: null,
            attempts: $attempts,
            bestAttempt: $best ?? $attempts[0] ?? null,
            standing: $standing,
        ))->headline();
    }
}
