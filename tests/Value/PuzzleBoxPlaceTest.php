<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PuzzleInBox;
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

    public function testBagsStandInTheOrderOfTheirLetters(): void
    {
        self::assertSame(['a', 'c', 'i', 'whole'], self::ids(PuzzleBoxPlace::inNumberOrder([
            new PuzzleBoxPlace('i', 'Bag I'),
            new PuzzleBoxPlace('whole', null, true),
            new PuzzleBoxPlace('c', 'C'),
            new PuzzleBoxPlace('a', 'Section A'),
        ])));
    }

    #[DataProvider('tiles')]
    public function testATileShowsWhatIsPrintedOnTheBag(null|string $label, int $place, string $text): void
    {
        self::assertSame($text, (new PuzzleInBox('puzzle', 'Harbour Lights', null, 1500, $label, false, $place))->tileText());
    }

    /**
     * @return iterable<array{null|string, int, string}>
     */
    public static function tiles(): iterable
    {
        yield ['Day 7', 2, '7'];
        yield ['Bag C', 2, 'C'];
        yield ['J', 7, 'J'];
        yield ['Bag I', 9, 'I'];
        yield ['Part I', 1, '1'];
        yield ['Part II', 2, '2'];
        yield ['Corner', 3, '3'];
        yield ['Vitamin c', 4, '4'];
        yield [null, 5, '5'];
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
