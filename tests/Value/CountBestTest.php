<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\StandingOrder;

/**
 * "Count the best N" (leagues plan §3.1) - the selector shared by event standings and leagues.
 */
final class CountBestTest extends TestCase
{
    public function testKeepsTheLowestValuesInTheInputsOrder(): void
    {
        $scores = [self::score(0, 300), self::score(1, 100), self::score(2, 900), self::score(3, 200)];

        self::assertSame([0, 1, 3], CountBest::select($scores, 3, true));
    }

    public function testHigherIsBetterKeepsTheHighestValues(): void
    {
        $scores = [self::score(0, 10), self::score(1, 25), self::score(2, 18)];

        self::assertSame([1, 2], CountBest::select($scores, 2, false));
    }

    public function testFinishedScoresAreKeptBeforeUnfinishedOnesUnlessTheTotalOnlyCounts(): void
    {
        $scores = [self::score(0, 3000), self::score(1, 1800, finished: false), self::score(2, 2500)];

        self::assertSame([0, 2], CountBest::select($scores, 2, true));
        self::assertSame([0, 2], CountBest::select($scores, 2, true, StandingOrder::FinishedRoundsFirst));
        self::assertSame([1, 2], CountBest::select($scores, 2, true, StandingOrder::TotalOnly));
    }

    public function testEqualValuesKeepTheEarlierOrderThenTheLowerIndex(): void
    {
        // A make-up round (order 5) after the regular round of the same value (order 2)
        $scores = [self::score(7, 500, order: 5), self::score(3, 500, order: 2), self::score(9, 500, order: 2)];

        self::assertSame([3], CountBest::select($scores, 1, true));
        self::assertSame([3, 9], CountBest::select($scores, 2, true));
    }

    public function testNAtLeastTheScoresKeepsAllAndNothingForNoN(): void
    {
        $scores = [self::score(4, 1), self::score(2, 2)];

        self::assertSame([4, 2], CountBest::select($scores, 2, true));
        self::assertSame([4, 2], CountBest::select($scores, 50, true));
        self::assertSame([], CountBest::select($scores, 0, true));
        self::assertSame([], CountBest::select([], 3, true));
    }

    /**
     * @return array{index: int, value: int, finished: bool, order: int}
     */
    private static function score(int $index, int $value, bool $finished = true, null|int $order = null): array
    {
        return ['index' => $index, 'value' => $value, 'finished' => $finished, 'order' => $order ?? $index];
    }
}
