<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;

final class PuzzlingTimeFormatterTest extends TestCase
{
    #[DataProvider('provideGaps')]
    public function testGapTime(int $seconds, string $expected): void
    {
        self::assertSame($expected, (new PuzzlingTimeFormatter())->gapTime($seconds));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideGaps(): iterable
    {
        yield 'seconds only' => [7, '+00:07'];
        yield 'minutes' => [725, '+12:05'];
        yield 'hours' => [3725, '+01:02:05'];
        yield 'three-digit hours' => [652738, '+181:18:58'];
    }

    #[DataProvider('provideShortTimes')]
    public function testShortTime(int $seconds, string $expected): void
    {
        self::assertSame($expected, (new PuzzlingTimeFormatter())->shortTime($seconds));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideShortTimes(): iterable
    {
        yield 'under an hour' => [2292, '38:12'];
        yield 'seconds only' => [7, '00:07'];
        yield 'hours' => [8095, '02:14:55'];
    }

    #[DataProvider('provideTimeLimits')]
    public function testTimeLimit(int $seconds, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{00A0}", ' ', (new PuzzlingTimeFormatter())->timeLimit($seconds)));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideTimeLimits(): iterable
    {
        yield 'under an hour' => [2700, '45 min'];
        yield 'one hour stays in minutes, as the hours beside it' => [3600, '60 min'];
        yield 'an hour and a half' => [5400, '90 min'];
        yield 'whole hours from two on' => [7200, '2 h'];
        yield 'no whole hours' => [9000, '150 min'];
        yield 'three hours' => [10800, '3 h'];
    }

    #[DataProvider('provideRoundedTimes')]
    public function testRoundedTime(int $seconds, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{00A0}", ' ', (new PuzzlingTimeFormatter())->roundedTime($seconds)));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideRoundedTimes(): iterable
    {
        yield 'never nothing' => [7, '1 min'];
        yield 'minutes' => [3310, '55 min'];
        yield 'rounded up to the hour' => [3580, '1 h'];
        yield 'hours and minutes' => [4380, '1 h 13'];
        yield 'one minute over' => [3660, '1 h 1'];
        yield 'rounded up to a full hour' => [7180, '2 h'];
        yield 'long' => [40000, '11 h 7'];
    }

    public function testRoundedTimeNeverBreaksOverTwoLines(): void
    {
        self::assertStringNotContainsString(' ', (new PuzzlingTimeFormatter())->roundedTime(4380));
    }
}
