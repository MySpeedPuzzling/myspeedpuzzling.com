<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\SearchHighlighter;
use SpeedPuzzling\Web\Value\SearchMatchedBrand;

final class SearchMatchedBrandTest extends TestCase
{
    /**
     * @return iterable<string, array{null|string, null|string, string}> brand, typed text, the brand with [what is marked]
     */
    public static function searches(): iterable
    {
        yield 'nothing typed' => ['Trefl', null, 'Trefl'];
        yield 'no brand' => [null, 'trefl', ''];
        yield 'the brand alone' => ['Ravensburger', 'RAVENSBURGER', '[Ravensburger]'];
        yield 'while it is typed' => ['Ravensburger', 'ravensb', '[Ravensb]urger'];
        yield 'with a piece count' => ['Ravensburger', 'ravensburger 500', '[Ravensburger]'];
        yield 'after the name' => ['Trefl', 'summer time trefl', '[Trefl]'];
        yield 'with a code' => ['Trefl', 'trefl 37533', '[Trefl]'];
        yield 'another brand' => ['Trefl', 'ravensburger 500', 'Trefl'];
        yield 'two words' => ['Cobble Hill', 'cobble hill 1000', '[Cobble Hill]'];
        yield 'written as one word' => ['Cobble Hill', 'cobblehill 1000', '[Cobble Hill]'];
        yield 'a small word goes along' => ['Bits and Pieces', 'bits and pieces 500', '[Bits and Pieces]'];
        yield 'one letter as a whole word' => ['D-Toys', 'd toys 500', '[D-Toys]'];
        yield 'a word inside another' => ['Thousand Pines', 'sand 500', 'Thousand Pines'];
        yield 'only words of many brands' => ['The Puzzle Co', 'the puzzle 500', 'The Puzzle Co'];
        yield 'a number with its unit' => ['500 Club', 'summer 500 pieces', '500 Club'];
    }

    #[DataProvider('searches')]
    public function testMarksWhatNamesTheBrand(null|string $brand, null|string $search, string $expected): void
    {
        $html = (new SearchHighlighter())->highlight($brand, SearchMatchedBrand::marked($brand, $search));

        self::assertSame($expected, str_replace(['<span class="search-highlight">', '</span>'], ['[', ']'], $html));
    }
}
