<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\BadgeProgress;
use SpeedPuzzling\Web\Value\BadgeProgressUnit;
use SpeedPuzzling\Web\Value\BadgeTier;

final class BadgeProgressTest extends TestCase
{
    #[DataProvider('numbers')]
    public function testNeverShowsMoreThanTheGoalExceptForATime(int $current, int $target, BadgeProgressUnit $unit, int $shown): void
    {
        self::assertSame($shown, (new BadgeProgress(BadgeTier::Bronze, $current, $target, 100, $unit))->shownValue());
    }

    /** @return iterable<string, array{int, int, BadgeProgressUnit, int}> */
    public static function numbers(): iterable
    {
        yield 'on the way' => [3, 5, BadgeProgressUnit::Count, 3];
        yield 'reached, not counted yet' => [11, 5, BadgeProgressUnit::Count, 5];
        yield 'a time, slower than the goal' => [5400, 3600, BadgeProgressUnit::Seconds, 5400];
    }
}
