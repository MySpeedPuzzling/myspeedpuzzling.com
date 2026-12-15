<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OwnBestOutlook;

final class OwnBestOutlookTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, OwnBestOutlook}>
     */
    public static function predictions(): iterable
    {
        // The player's feedback of 2026-12-15: first solve 49:15, "≈ 50 min for you"
        yield 'slower than the best time' => [2995, 3000, 2955, OwnBestOutlook::BarHigh];
        yield 'only the rounded time reaches it' => [2900, 3000, 2955, OwnBestOutlook::BarHigh];
        yield 'only the rounded time is under it' => [2960, 2700, 2955, OwnBestOutlook::BarHigh];
        yield 'the same time' => [2955, 2955, 2955, OwnBestOutlook::BarHigh];
        yield 'a little faster' => [2840, 2820, 2955, OwnBestOutlook::WithinReach];
        yield 'clearly faster' => [2700, 2700, 2955, OwnBestOutlook::Likely];
    }

    #[DataProvider('predictions')]
    public function testHowThePredictionStandsNextToTheBestTime(int $predicted, int $shown, int $best, OwnBestOutlook $expected): void
    {
        self::assertSame($expected, OwnBestOutlook::of($predicted, $shown, $best));
    }
}
