<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\UnfinishedFinishEstimate;

final class UnfinishedFinishEstimateTest extends TestCase
{
    /**
     * The four production results with a real later total the factors were chosen on (2026-11-30). Their ranges are
     * pinned - a change of the factors shows here, together with which real totals the range still catches.
     *
     * @return iterable<string, array{int, int, int, int, int, int, bool}>
     */
    public static function productionBackTest(): iterable
    {
        // placed, total, limit, expected low, expected high, the real later total, caught by the range
        yield '473/500 in 120 min, finished in 2:03:08' => [473, 500, 7200, 7320, 7560, 7388, true];
        yield '480/500 in 120 min, finished in 2:04:04 (4 s above the range)' => [480, 500, 7200, 7260, 7440, 7444, false];
        yield '469/500 in 75 min, finished in 1:17:00' => [469, 500, 4500, 4560, 4740, 4620, true];
        yield '900/1000 in 150 min, finished in 3:49:15 after a break' => [900, 1000, 9000, 9300, 9840, 13755, false];
    }

    #[DataProvider('productionBackTest')]
    public function testProductionBackTest(
        int $placed,
        int $total,
        int $limitSeconds,
        int $expectedLow,
        int $expectedHigh,
        int $realTotal,
        bool $caught,
    ): void {
        $estimate = UnfinishedFinishEstimate::from($placed, $total, $limitSeconds);

        self::assertNotNull($estimate);
        self::assertSame($expectedLow, $estimate->lowSeconds);
        self::assertSame($expectedHigh, $estimate->highSeconds);
        self::assertSame($total - $placed, $estimate->piecesLeft);
        self::assertSame($caught, $realTotal >= $estimate->lowSeconds && $realTotal <= $estimate->highSeconds);
    }

    public function testRangeIsOwnPaceScaledForTheEndPhaseAndRoundedOutwardsToTheMinute(): void
    {
        // 400 pieces in 60 min = 9 s/piece; 100 left × 0.3 × 9 = 270 s, × 0.8 × 9 = 720 s
        $estimate = UnfinishedFinishEstimate::from(400, 500, 3600);

        self::assertNotNull($estimate);
        self::assertSame(3600 + 240, $estimate->lowSeconds); // 3870 s rounded down to 64 min
        self::assertSame(3600 + 720, $estimate->highSeconds); // exactly 72 min stays
        self::assertSame(0, $estimate->lowSeconds % 60);
        self::assertSame(0, $estimate->highSeconds % 60);
    }

    public function testNeverEndsBeforeTheLimit(): void
    {
        // One piece left of a fast round: the estimate still starts at the limit, never below it
        $estimate = UnfinishedFinishEstimate::from(999, 1000, 1800);

        self::assertNotNull($estimate);
        self::assertGreaterThanOrEqual(1800, $estimate->lowSeconds);
        self::assertGreaterThan($estimate->lowSeconds, $estimate->highSeconds);
    }

    public function testAPairUsesTheResultsOwnPaceToo(): void
    {
        // Pairs and teams: the result's pace within the limit is already theirs together - no per-person scaling
        self::assertEquals(
            UnfinishedFinishEstimate::from(300, 500, 3600),
            UnfinishedFinishEstimate::from(300, 500, 3600),
        );
    }

    /**
     * @return iterable<string, array{int, int, null|int}>
     */
    public static function noEstimate(): iterable
    {
        yield 'limit unknown' => [473, 500, null];
        yield 'limit zero' => [473, 500, 0];
        yield 'nothing placed' => [0, 500, 7200];
        yield 'all placed (a finished solve)' => [500, 500, 7200];
        yield 'more than the puzzle' => [501, 500, 7200];
    }

    #[DataProvider('noEstimate')]
    public function testNoEstimate(int $placed, int $total, null|int $limitSeconds): void
    {
        self::assertNull(UnfinishedFinishEstimate::from($placed, $total, $limitSeconds));
    }

    public function testForResultOnlyForAnUnfinishedResultWithoutALaterTotal(): void
    {
        self::assertNotNull(UnfinishedFinishEstimate::forResult(473, 500, 7200, null));
        // A later total is the real one - no estimate beside it
        self::assertNull(UnfinishedFinishEstimate::forResult(473, 500, 7200, 7388));
        // A finished or relax result has no pieces placed
        self::assertNull(UnfinishedFinishEstimate::forResult(null, 500, 7200, null));
        self::assertNull(UnfinishedFinishEstimate::forResult(473, 500, null, null));
    }
}
