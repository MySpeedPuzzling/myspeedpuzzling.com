<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RoundedDownCount;

final class RoundedDownCountTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function counts(): iterable
    {
        yield 'small stays' => [94, 94];
        yield 'nothing' => [0, 0];
        yield 'thousands' => [1271, 1270];
        yield 'puzzlers' => [12884, 12800];
        yield 'catalogue' => [49329, 49300];
        yield 'solve times' => [625048, 625000];
        yield 'millions' => [1234567, 1230000];
        yield 'exact' => [12000, 12000];
    }

    #[DataProvider('counts')]
    public function testAFloorOfThreeSignificantDigits(int $count, int $expected): void
    {
        self::assertSame($expected, RoundedDownCount::of($count));
    }
}
