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
        yield 'the bags of a big puzzle, and all of them as one' => [
            ['Harbour Lights Bag C' => 1500, 'Harbour Lights' => 6000, 'Harbour Lights Bag A' => 1500, 'Harbour Lights Bag D' => 1500, 'Harbour Lights Bag B' => 1500],
            'Harbour Lights', 4,
            ['Harbour Lights Bag A | Bag A', 'Harbour Lights Bag B | Bag B', 'Harbour Lights Bag C | Bag C', 'Harbour Lights Bag D | Bag D', 'Harbour Lights = all'],
        ];
        yield 'two of ten bags, called by two words' => [
            ['Harbour Lights, Bag J' => 4000, 'Harbour Lights, Section A' => 4000],
            'Harbour Lights', 10,
            ['Harbour Lights, Section A | Section A', 'Harbour Lights, Bag J | Bag J'],
        ];
        yield 'the bag in brackets after a name of its own' => [
            ['Market Square: Fish Stall (bag B)' => 500, 'Market Square: Baker (bag A)' => 500],
            'Market Square', 2,
            ['Market Square: Baker (bag A) | Bag A', 'Market Square: Fish Stall (bag B) | Bag B'],
        ];
        yield 'I is the ninth among letters' => [
            ['Museum Part I' => 1500, 'Museum Part H' => 1500, 'Museum Part A' => 1500],
            'Museum', 9,
            ['Museum Part A | Part A', 'Museum Part H | Part H', 'Museum Part I | Part I'],
        ];
        yield 'a word that ends like a letter is none' => [
            ['WALD 500 TEILE' => 500, 'MEER 1000 TEILE' => 1000, "Jour d'été" => 500, "JOUR D'HIVER" => 500],
            '', 4,
            ["JOUR D'HIVER", "Jour d'été", 'MEER 1000 TEILE', 'WALD 500 TEILE'],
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
        self::assertTrue(PuzzleBoxDrafter::numberedApart('Harbour Bag A', 'Harbour Bag I'));
        self::assertTrue(PuzzleBoxDrafter::numberedApart('Pony Part I', 'Pony Part II'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Harbour Bag A', 'Harbour, Section A'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Advent Day 7', 'Advent calendar - Door 7'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Advent Day 7', 'Advent'));
        self::assertFalse(PuzzleBoxDrafter::numberedApart('Happy Days', 'Happy Days No. 6'));
    }
}
