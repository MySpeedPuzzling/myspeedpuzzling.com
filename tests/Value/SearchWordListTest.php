<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SearchWordList;
use SpeedPuzzling\Web\Value\SearchWordMatch;

final class SearchWordListTest extends TestCase
{
    public function testOneMistakeIsALetterMissingExtraReplacedOrSwapped(): void
    {
        $examples = [
            ['panda', 'panda', 0], ['pnda', 'panda', 1], ['pandda', 'panda', 1], ['pamda', 'panda', 1], ['pnada', 'panda', 1],
            ['apnda', 'panda', 1], ['pand', 'panda', 1], ['apndaa', 'panda', 2], ['castrolnad', 'castorland', 2], ['cat', 'dog', 3],
        ];

        foreach ($examples as [$typed, $word, $edits]) {
            self::assertSame($edits, SearchWordList::editDistance($typed, $word), $typed);
            self::assertSame($edits, SearchWordList::editDistance($word, $typed), $typed);
        }
    }

    public function testNearWordsNearestFirstThenTheMostPuzzles(): void
    {
        $words = SearchWordList::fromCounts(['castle' => 5, 'castles' => 90, 'cattle' => 9, 'rattle' => 99, 'battles' => 99, 'cas' => 9, 'single' => 1]);

        self::assertEquals([
            new SearchWordMatch('cattle', 1, 9),
            new SearchWordMatch('castle', 1, 5),
            new SearchWordMatch('castles', 2, 90),
        ], $words->near('catle', 2, 2, 10));
        self::assertCount(1, $words->near('catle', 2, 2, 1));
        self::assertSame([], $words->near('sinle', 1, 2, 10));
        self::assertCount(1, $words->near('sinle', 1, 1, 10));
    }

    public function testOnlyWordsOfPlainLettersAreListed(): void
    {
        $words = SearchWordList::fromCounts(['panda' => 3, '1000' => 9, 'rb500' => 9, 'кошка' => 9, "cat\n" => 9]);

        self::assertSame(1, $words->count());
        self::assertSame(3, $words->puzzlesWith('panda'));
        self::assertSame(0, $words->puzzlesWith('1000'));
        self::assertTrue($words->knows('panda'));
        self::assertTrue($words->knows('and'));
        self::assertFalse($words->knows('pandas'));
        self::assertSame(['panda', 'cat'], SearchWordList::wordsOf('panda (cat) 1000 rb500 кошка no-1 panda', 3));
    }
}
