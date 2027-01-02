<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PuzzleBagName;
use SpeedPuzzling\Web\Value\PuzzleNames;

final class PuzzleBagNameTest extends TestCase
{
    #[DataProvider('provideNames')]
    public function testTheMarkOfABag(null|string $label, string $name, null|string $mark): void
    {
        self::assertSame($mark, PuzzleBagName::markOf($label, $name, 'The Great Harbour'));
    }

    /**
     * @return iterable<string, array{null|string, string, null|string}>
     */
    public static function provideNames(): iterable
    {
        yield 'label' => ['Bag C', 'Whatever', 'C'];
        yield 'bare letter' => ['c', 'Whatever', 'C'];
        yield 'bare number' => ['12', 'Whatever', '12'];
        yield 'name' => [null, 'The Great Harbour, Bag C', 'C'];
        yield 'many bags' => [null, 'The Great Harbour - Beutel AB', 'AB'];
        yield 'name first' => [null, 'Section 3: The Great Harbour', '3'];
        yield 'one word' => [null, 'The Great Harbour, Bag castle', 'castle'];
        yield 'no bag' => [null, 'Bag of Cats', null];
        yield 'a calendar' => ['Day 7', 'The Great Harbour, Day 7', null];
        yield 'another puzzle' => [null, 'The Great Harbour at Night', null];
    }

    public function testWhatWasTyped(): void
    {
        self::assertSame(['C', 'C', '3', 'left corner', null, null], array_map(PuzzleBagName::typed(...), ['c', ' Beutel c ', '#3', 'left  corner', ' ', '"']));
    }

    public function testTheNameOfANewBagFits(): void
    {
        self::assertSame('The Great Harbour, Bag C', PuzzleBagName::inCatalogue('The Great Harbour', 'C'));
        $long = PuzzleBagName::inCatalogue(str_repeat('ž', PuzzleNames::MAX_NAME_LENGTH), 'C');
        self::assertSame(PuzzleNames::MAX_NAME_LENGTH, mb_strlen($long));
        self::assertStringEndsWith(', Bag C', $long);
    }

    public function testTheirOrder(): void
    {
        $marks = ['castle', 'AA', '10', 'C', 'A', '2'];
        usort($marks, PuzzleBagName::compare(...));

        self::assertSame(['2', '10', 'A', 'C', 'AA', 'castle'], $marks);
    }
}
