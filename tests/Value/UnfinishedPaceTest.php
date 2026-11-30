<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UnfinishedPace;

/**
 * An unfinished result's PPM = pieces placed ÷ the time limit in minutes (docs/features/competitions-management/
 * unfinished-results-plan.md "PPM from the time limit") - the same maths as a finished time's PPM.
 */
final class UnfinishedPaceTest extends TestCase
{
    public function testPiecesPlacedWithinTheLimit(): void
    {
        // The production rows of 2026-11-30: 473 in 120 min, 900 in 150 min, 469 in 75 min
        self::assertSame(3.94, UnfinishedPace::ppm(473, 7200));
        self::assertSame(6.0, UnfinishedPace::ppm(900, 9000));
        self::assertSame(6.25, UnfinishedPace::ppm(469, 4500));
    }

    public function testAPairsPaceIsSharedLikeAFinishedPairs(): void
    {
        self::assertSame(1.97, UnfinishedPace::ppm(473, 7200, 2));
        self::assertSame(
            (new SolvingTime(7200))->calculatePpm(473, 2),
            UnfinishedPace::ppm(473, 7200, 2),
        );
    }

    public function testNoLimitKnownMeansNoPace(): void
    {
        self::assertNull(UnfinishedPace::ppm(473, null));
        self::assertNull(UnfinishedPace::ppm(473, 0));
        self::assertNull(UnfinishedPace::ppm(0, 7200));
    }
}
