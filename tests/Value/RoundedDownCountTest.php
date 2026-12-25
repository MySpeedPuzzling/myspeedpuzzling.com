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
        yield 'thousands' => [1271, 1000];
        yield 'puzzlers' => [12888, 12500];
        yield 'catalogue' => [49364, 49000];
        yield 'fifty thousand by itself' => [50012, 50000];
        yield 'solve times' => [625048, 625000];
        yield 'millions' => [1234567, 1234500];
        yield 'exact' => [12000, 12000];
    }

    #[DataProvider('counts')]
    public function testAFloorToTheNearestFiveHundred(int $count, int $expected): void
    {
        self::assertSame($expected, RoundedDownCount::of($count));
    }

    public function testANoBreakSpaceBetweenTheThousandsNeverAComma(): void
    {
        self::assertSame("12\u{a0}500", RoundedDownCount::format(12888));
        self::assertSame("1\u{a0}000", RoundedDownCount::format(1271));
        self::assertSame("1\u{a0}234\u{a0}500", RoundedDownCount::format(1234567));
        self::assertSame('640', RoundedDownCount::format(640));
    }
}
