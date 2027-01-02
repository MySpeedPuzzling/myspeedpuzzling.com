<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\SolvingTime;
use PHPUnit\Framework\TestCase;

class SolvingTimeTest extends TestCase
{
    #[DataProvider('provideFromInputData')]
    public function testFromInput(string $input, int $expected): void
    {
        $time = SolvingTime::fromUserInput($input);

        self::assertSame($expected, $time->seconds);
    }

    /**
     * @return Generator<array{string, int}>
     */
    public static function provideFromInputData(): Generator
    {
        yield ['1:01:06', 3666];
        yield ['01:06', 66];
        yield ['1:1', 61];
        yield ['1:1:1', 3661];
    }

    /**
     * The handlers refuse from exactly 100 pieces a minute per person
     *
     * @return Generator<string, array{null|int, int, int, bool}>
     */
    public static function provideTooFast(): Generator
    {
        yield '100 a minute' => [300, 500, 1, true];
        yield 'a second slower' => [301, 500, 1, false];
        yield 'a pair at 100 each' => [150, 500, 2, true];
        yield 'a pair, a second slower' => [151, 500, 2, false];
        yield 'nobody counted is one person' => [300, 500, 0, true];
        yield 'no time' => [null, 500, 1, false];
        yield 'no pieces' => [1, 0, 1, false];
    }

    #[DataProvider('provideTooFast')]
    public function testIsTooFastFor(null|int $seconds, int $pieces, int $people, bool $expected): void
    {
        self::assertSame($expected, new SolvingTime($seconds)->isTooFastFor($pieces, $people));
    }
}
