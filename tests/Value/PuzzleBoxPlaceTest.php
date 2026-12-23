<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

final class PuzzleBoxPlaceTest extends TestCase
{
    public function testTheSameDayTwiceStandsSideBySideAndAllAsOneIsLast(): void
    {
        self::assertSame(['day-3', 'day-4', 'day-4-again', 'day-12', 'whole'], self::ids(PuzzleBoxPlace::inNumberOrder([
            new PuzzleBoxPlace('day-4', 'Day 4'),
            new PuzzleBoxPlace('day-12', 'Day 12'),
            new PuzzleBoxPlace('whole', null, true),
            new PuzzleBoxPlace('day-4-again', '4 of 24'),
            new PuzzleBoxPlace('day-3', 'Day 3'),
        ])));
    }

    public function testOneWithoutANumberLeavesTheOrderAlone(): void
    {
        self::assertSame(['b', 'none', 'a'], self::ids(PuzzleBoxPlace::inNumberOrder([
            new PuzzleBoxPlace('b', '2'),
            new PuzzleBoxPlace('none'),
            new PuzzleBoxPlace('a', '1'),
        ])));
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @return list<string>
     */
    private static function ids(array $places): array
    {
        return array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $places);
    }
}
