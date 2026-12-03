<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\Statistics;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\Statistics\OverallStatistics;
use SpeedPuzzling\Web\Value\Statistics\PerCategoryStatistics;
use SpeedPuzzling\Web\Value\Statistics\PiecesStatistics;

/**
 * Relax solves (no time) count everywhere on the statistics page: in the puzzle size cards and the pieces chart, and
 * as the timed / relax split under "Puzzle solved" - the times come from the timed solves only
 */
final class RelaxSolvesStatisticsTest extends TestCase
{
    public function testSizeCardCountsRelaxSolvesOnTopOfTimedOnes(): void
    {
        $statistics = new PerCategoryStatistics([
            self::solve(500, time: 1800),
            self::solve(500, time: 2400),
            self::solve(500, time: null),
        ]);

        $card = self::card($statistics, 500);

        self::assertSame(3, $card->count);
        self::assertSame(2, $card->timedCount);
        self::assertSame(1, $card->relaxCount);
        self::assertSame(1800, $card->fastestTime);
        self::assertSame(2100, $card->averageTime);
        self::assertSame(1, $statistics->solvedPuzzle->relaxCount);
        self::assertSame(3, $statistics->solvedPuzzle->count);
    }

    public function testRelaxOnlySizeHasACardWithoutTimes(): void
    {
        $statistics = new PerCategoryStatistics([
            self::solve(1000, time: null),
            self::solve(1000, time: null),
            self::solve(500, time: 1800),
        ]);

        $card = self::card($statistics, 1000);

        self::assertSame(2, $card->count);
        self::assertSame(0, $card->timedCount);
        self::assertSame(2, $card->relaxCount);
        self::assertNull($card->fastestTime);
        self::assertNull($card->averageTime);

        // The most solved size first
        self::assertSame([1000, 500], array_map(static fn (PiecesStatistics $piecesStatistics): int => $piecesStatistics->pieces, $statistics->perPieces));
    }

    public function testUnfinishedAndRelayResultsAreNoRelaxSolves(): void
    {
        $statistics = new PerCategoryStatistics([
            self::solve(500, time: null, piecesPlaced: 320),
            self::solve(500, time: null, relayTotalSeconds: 5400),
        ]);

        self::assertSame([], $statistics->perPieces);
        self::assertSame(0, $statistics->solvedPuzzle->relaxCount);
    }

    public function testSuspiciousRelaxSolveIsNotCounted(): void
    {
        $statistics = new PerCategoryStatistics([
            self::solve(500, time: null, suspicious: true),
        ]);

        self::assertSame([], $statistics->perPieces);
        self::assertSame(0, $statistics->solvedPuzzle->relaxCount);
    }

    public function testOverallPiecesChartAndSplitIncludeRelaxSolves(): void
    {
        $solo = new PerCategoryStatistics([
            self::solve(500, time: 1800),
            self::solve(1000, time: null),
        ]);
        $duo = new PerCategoryStatistics([
            self::solve(1000, time: null),
        ]);
        $team = new PerCategoryStatistics([]);

        $overall = new OverallStatistics($solo, $duo, $team);

        self::assertSame([1000 => 2, 500 => 1], $overall->perPiecesCount);
        self::assertSame(3, $overall->solvedPuzzle->count);
        self::assertSame(2, $overall->solvedPuzzle->relaxCount);
    }

    private static function card(PerCategoryStatistics $statistics, int $pieces): PiecesStatistics
    {
        foreach ($statistics->perPieces as $piecesStatistics) {
            if ($piecesStatistics->pieces === $pieces) {
                return $piecesStatistics;
            }
        }

        self::fail(sprintf('No card for %d pieces', $pieces));
    }

    private static function solve(
        int $pieces,
        null|int $time,
        null|int $piecesPlaced = null,
        null|int $relayTotalSeconds = null,
        bool $suspicious = false,
    ): SolvedPuzzle {
        static $sequence = 0;
        $sequence++;

        return new SolvedPuzzle(
            timeId: 'time-' . $sequence,
            playerId: 'player-1',
            playerName: 'player-1',
            playerCode: 'PLAYER-1',
            playerCountry: null,
            puzzleId: 'puzzle-' . $sequence,
            puzzleName: 'Puzzle ' . $sequence,
            puzzleAlternativeNames: new PuzzleNames(),
            manufacturerName: 'Manufacturer',
            piecesCount: $pieces,
            time: $time,
            puzzleImage: null,
            puzzleImageRatio: null,
            comment: null,
            trackedAt: new DateTimeImmutable('2026-11-20 12:00:00'),
            finishedPuzzlePhoto: null,
            teamId: null,
            players: null,
            solvedTimes: 1,
            puzzleIdentificationNumber: null,
            finishedAt: new DateTimeImmutable('2026-11-20 12:00:00'),
            firstAttempt: false,
            unboxed: false,
            isPrivate: false,
            competitionId: null,
            competitionShortcut: null,
            competitionName: null,
            competitionSlug: null,
            piecesPlaced: $piecesPlaced,
            relayTotalSeconds: $relayTotalSeconds,
            suspicious: $suspicious,
        );
    }
}
