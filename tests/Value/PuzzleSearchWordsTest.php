<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PuzzleSearchStretch;
use SpeedPuzzling\Web\Value\PuzzleSearchWord;
use SpeedPuzzling\Web\Value\PuzzleSearchWords;
use SpeedPuzzling\Web\Value\SearchText;

final class PuzzleSearchWordsTest extends TestCase
{
    /**
     * @param null|list<string> $expected each word, "=500" for a word that is the piece count only
     */
    #[DataProvider('texts')]
    public function testWords(string $typed, null|array $expected): void
    {
        $words = PuzzleSearchWords::fromFolded(SearchText::fold($typed))?->words;

        self::assertSame($expected, $words === null ? null : array_map(
            static fn (PuzzleSearchWord $word): string => ($word->names === [] ? '=' : '') . $word->text,
            $words,
        ));
    }

    /**
     * @return iterable<string, array{string, null|list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'nothing' => ['', null];
        yield 'punctuation only' => ['- & -', null];
        yield 'one word' => ['summer', null];
        yield 'one number' => ['500', null];
        yield 'several' => ['Summer Time Trefl', ['summer', 'time', 'trefl']];
        yield 'separators and edges' => ['summer-time, "Trefl" (500) & Co.', ['summer-time', 'trefl', '500', 'co']];
        yield 'no space after a comma' => ['trefl,500', ['trefl', '500']];
        yield 'thousands' => ['trefl 1,000 1.500', ['trefl', '1000', '1500']];
        yield 'a unit' => ['trefl 500 pieces', ['trefl', '=500']];
        yield 'a unit alone with its number' => ['500 pcs', ['=500']];
        yield 'a unit without a space' => ['500pc trefl', ['=500', 'trefl']];
        yield 'Czech' => ['trefl 500 dílků', ['trefl', '=500']];
        yield 'French' => ['trefl 500 pièces', ['trefl', '=500']];
        yield 'German' => ['trefl 500 Teile', ['trefl', '=500']];
        yield 'Japanese' => ['trefl 500ピース', ['trefl', '=500']];
        yield 'a unit still being typed' => ['trefl 500 pi', ['trefl', '=500']];
        yield 'the start of a unit in the middle is a word' => ['500 pie trefl', ['500', 'pie', 'trefl']];
        yield 'a unit without a number is a word' => ['bits and pieces', ['bits', 'and', 'pieces']];
        yield 'as many as are looked at' => ['a b c d e f g h', ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h']];
        yield 'too many' => ['a b c d e f g h i', null];
    }

    public function testAShortWordStartsAWordAndIsAWholeBrandWordUnlessStillTyped(): void
    {
        $typed = PuzzleSearchWord::of('of', isLast: false);
        self::assertSame(["%\nof%", '% of%'], $typed->names);
        self::assertSame('% of %', $typed->brandWord);
        self::assertNull($typed->brandStart);
        self::assertNull($typed->artist);

        self::assertSame('% of%', PuzzleSearchWord::of('of', isLast: true)->brandWord);
        self::assertSame(['%time%'], PuzzleSearchWord::of('time', isLast: false)->names);
    }

    public function testOnlyTheFirstTwoDigitsStandForALongerPieceCount(): void
    {
        self::assertSame('50%', PuzzleSearchWord::of('50', isLast: true)->piecesStart);
        self::assertNull(PuzzleSearchWord::of('50', isLast: false)->piecesStart);
        self::assertNull(PuzzleSearchWord::of('100', isLast: true)->piecesStart);
        self::assertSame(100, PuzzleSearchWord::of('100', isLast: true)->pieces);
        // An EAN is no piece count
        self::assertNull(PuzzleSearchWord::of('4005556147090', isLast: true)->pieces);
    }

    public function testStretchesAreTheRunsOfNeighbouringWordsLongestFirst(): void
    {
        $words = PuzzleSearchWords::fromFolded('summer time 500');

        self::assertNotNull($words);
        self::assertSame(
            [[2, '(summer time|time 500)'], [1, '(summer|time|500)']],
            array_map(static fn (PuzzleSearchStretch $stretch): array => [$stretch->words, $stretch->contains], $words->stretches),
        );
    }
}
