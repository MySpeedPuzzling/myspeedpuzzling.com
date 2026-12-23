<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleBoxes;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDrafter;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleToBox;

final class PuzzleBoxDrafterTest extends TestCase
{
    /**
     * @param array<string, int> $puzzles Name => pieces
     * @param list<string> $places "name | label", the whole with "= all"
     */
    #[DataProvider('boxes')]
    public function testABoxIsWorkedOutFromTheNames(array $puzzles, string $name, int $count, array $places): void
    {
        $draft = PuzzleBoxDrafter::draft(array_map(static fn (string $puzzle, int $pieces): PuzzleToBox => new PuzzleToBox($puzzle, $puzzle, $pieces), array_keys($puzzles), array_values($puzzles)));

        self::assertSame($name, $draft->name);
        self::assertSame($count, $draft->puzzlesCount);
        self::assertSame($places, array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId . ($place->label !== null ? ' | ' . $place->label : '') . ($place->wholeAsOne ? ' = all' : ''), $draft->places));
    }

    /**
     * @return iterable<string, array{array<string, int>, string, int, list<string>}>
     */
    public static function boxes(): iterable
    {
        yield 'a calendar with a missing day, one spelled differently, and all of it as one' => [
            ['Reindeer Advent Calendar Day 10' => 54, 'Reindeer Advent Calendar - Day 2' => 54, 'Reindeer Advent Calendar Day 1' => 54, 'Advent Calendar Reindeer!' => 540],
            'Reindeer Advent Calendar', 10,
            ['Reindeer Advent Calendar Day 1 | Day 1', 'Reindeer Advent Calendar - Day 2 | Day 2', 'Reindeer Advent Calendar Day 10 | Day 10', 'Advent Calendar Reindeer! = all'],
        ];
        yield 'one day twice is one day' => [
            ['Reindeer Day 1' => 54, 'Reindeer Day 2' => 54, 'Reindeer - Day 2' => 54],
            'Reindeer', 2, ['Reindeer Day 1 | Day 1', 'Reindeer - Day 2 | Day 2', 'Reindeer Day 2 | Day 2'],
        ];
        yield 'a number at the end' => [
            ['Donuts: 11' => 50, 'Donuts: 2' => 50],
            'Donuts', 11, ['Donuts: 2 | 2', 'Donuts: 11 | 11'],
        ];
        yield 'of four, one not known' => [
            ['Family Time no. 3 of 4' => 1000, 'Family Time no. 2 of 4' => 1000, 'Family Time 4x1000' => 1000],
            'Family Time', 4, ['Family Time no. 2 of 4 | 2 of 4', 'Family Time no. 3 of 4 | 3 of 4', 'Family Time 4x1000'],
        ];
        yield 'roman numbers' => [
            ['Pony Part IV' => 49, 'Pony Part I' => 49, 'Pony Part III' => 49],
            'Pony', 4, ['Pony Part I | Part I', 'Pony Part III | Part III', 'Pony Part IV | Part IV'],
        ];
        yield 'names of their own' => [
            ['Love Potion' => 100, 'Good Fortune Potion' => 100],
            '', 2, ['Good Fortune Potion', 'Love Potion'],
        ];
        yield 'a set named first' => [
            ['Colors 8-in-1: Macarons' => 300, 'Colors 8-in-1: Chameleon' => 750],
            'Colors 8-in-1', 8, ['Colors 8-in-1: Chameleon', 'Colors 8-in-1: Macarons'],
        ];
        yield 'a number in one name only is a name' => [
            ['The Christmas Show 16' => 1000, 'The Christmas Show' => 1000],
            'The Christmas Show', 2, ['The Christmas Show', 'The Christmas Show 16'],
        ];
    }

    public function testTwoNumbersOfOneBoxAreNeverTheSamePuzzle(): void
    {
        self::assertTrue(PuzzleBoxDrafter::numberedApart('Advent Day 7', 'Advent Day 8'));
        self::assertTrue(PuzzleBoxDrafter::numberedApart('Happy Days 1 of 4', 'Happy Days 2 of 4'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Advent Day 7', 'Advent calendar - Door 7'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Advent Day 7', 'Advent'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Happy Days', 'Happy Days No. 6'));
    }
}
