<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SearchRepair;
use SpeedPuzzling\Web\Value\SearchTypingMistakes;
use SpeedPuzzling\Web\Value\SearchWordList;

/**
 * The rule that repairs a search's typing mistakes, over a small list of invented counts.
 */
final class SearchTypingMistakesTest extends TestCase
{
    private const array PUZZLES = [
        'harry' => 60, 'potter' => 40, 'poster' => 30, 'porter' => 4, 'poker' => 12, 'red' => 200, 'panda' => 50, 'pandas' => 9,
        'world' => 300, 'map' => 80, 'christmas' => 900, 'tree' => 150, 'halloween' => 90, 'pumpkin' => 40, 'butterfly' => 70,
        'butterflies' => 60, 'disney' => 500, 'mickey' => 90, 'mouse' => 80, 'ravensburger' => 5000, 'castorland' => 900,
        'clementoni' => 1200, 'schmidt' => 800, 'trefl' => 1500, 'thomas' => 300, 'kinkade' => 280, 'vincent' => 60, 'van' => 200,
        'gogh' => 90, 'claude' => 40, 'monet' => 50, 'starry' => 20, 'night' => 200, 'sunflowers' => 40, 'lighthouse' => 120,
        'eiffel' => 30, 'tower' => 90, 'neuschwanstein' => 60, 'venice' => 80, 'new' => 200, 'york' => 90, 'london' => 90,
        'elephant' => 40, 'library' => 30, 'garden' => 150, 'wasgij' => 100, 'jan' => 200, 'haasteren' => 180, 'puzzle' => 90,
        'weihnachten' => 20, 'cat' => 300, 'cats' => 200, 'dogs' => 90, 'zebra' => 9, 'penguin' => 20, 'sunset' => 90,
        'tractor' => 9, 'bear' => 90, 'zachary' => 5, 'martinet' => 3, 'petersens' => 2, 'ravensburg' => 6, 'poterie' => 4, 'eifel' => 1, 'brass' => 2, 'lonely' => 1, 'katze' => 20, 'hund' => 20,
    ];

    public function testTypingMistakesAreRepaired(): void
    {
        $words = SearchWordList::fromCounts(self::PUZZLES);

        $examples = [
            // A letter missing, extra, replaced, swapped with its neighbour
            'red pandaa' => 'red panda', 'red pnada' => 'red panda', 'wrld map' => 'world map', 'wolrd map' => 'world map',
            'harry pottre' => 'harry potter', 'harry pottter' => 'harry potter', 'eifel tower' => 'eiffel tower',
            'starry nigth' => 'starry night', 'new yrok' => 'new york', 'clade monet' => 'claude monet',
            'mikey mouse' => 'mickey mouse', 'vincent van gohg' => 'vincent van gogh',
            // The first letter extra or swapped
            'red apnda' => 'red panda', 'new yyork' => 'new york',
            // One word
            'chrismas' => 'christmas', 'hallowen' => 'halloween', 'pumkin' => 'pumpkin', 'buterfly' => 'butterfly',
            'btuterfly' => 'butterfly', 'disnye' => 'disney', 'ravensburgr' => 'ravensburger', 'trefll' => 'trefl',
            'londn' => 'london', 'elehpant' => 'elephant', 'wasgji' => 'wasgij', 'weihnchten' => 'weihnachten',
            // Two mistakes in a long word, when another word stands beside it
            'jan van haastern' => 'jan van haasteren', 'castrolnad cats' => 'castorland cats',
            // Two mistyped words; accents, capitals, punctuation and a piece count stay what they are
            'chritsmas pumkin' => 'christmas pumpkin', 'Ravensburgr: Dinsey' => 'ravensburger: disney', 'Schmdit, 1000' => 'schmidt, 1000',
            'Málaga ravnesburger red' => null,
        ];

        foreach ($examples as $typed => $expected) {
            self::assertSame($expected, self::best($typed, $words), $typed);
        }
    }

    public function testWhatIsNoTypingMistakeStaysAsTyped(): void
    {
        $words = SearchWordList::fromCounts(self::PUZZLES);

        $examples = [
            // Listed words, also in a combination nobody has
            'harry potter', 'cats dogs zebra penguin', 'sunset tractor lighthouse', 'hund katze',
            // Still being typed, and any other part of a word alone
            'harry pott', 'ravensb', 'butterfl', 'jan van haast', 'hary',
            // Surnames near a word of a few puzzles
            'petersen', 'martinez',
            // Piece counts, barcodes, catalogue numbers, a player's code
            'cat 1000', '4005556000000', 'rb500x', '12 002 000', '#pandaa',
            // Short words and other scripts
            'owl', 'fxo', 'map cta', 'ピカチュウ', '富士山', 'кошка', '', ' ', '...',
            // Two mistakes in a word below eight letters (kinkade)
            'thomas kinkaid',
            // Nothing near
            'novakova', 'qwerty', 'zzzz', 'weihnachtsmarktzauber', 'krtek', 'chouette', 'red krtek',
            // Another first letter is another word
            'red bandas', 'pearr tree', 'silly gear',
            // More than two unknown words, more than eight words
            'red pandaa chrismas pumkin', 'a b c d e f g h pandaa',
        ];

        foreach ($examples as $typed) {
            self::assertSame([], SearchTypingMistakes::repairs($typed, $words), $typed);
        }
    }

    public function testAnotherWordBesideItAllowsMoreThanAWordAlone(): void
    {
        $words = SearchWordList::fromCounts(self::PUZZLES);

        // Alone: from five letters, one mistake, a word of five puzzles
        self::assertSame('cat bear', self::best('cat baer', $words));
        self::assertNull(self::best('baer', $words));
        self::assertSame('red castorland', self::best('red castrolnad', $words));
        self::assertNull(self::best('castrolnad', $words));
        self::assertSame('red brass', self::best('red brasss', $words));
        self::assertNull(self::best('brasss', $words));

        // A word of a single puzzle is never put in
        self::assertNull(self::best('red lonley', $words));
    }

    public function testAKnownWordBesideOthersMayBeATypingMistakeToo(): void
    {
        $words = SearchWordList::fromCounts(self::PUZZLES);

        // Only a part of listed words (zachary), the start of one (poterie), a word of a single puzzle (Eifel)
        self::assertSame('harry potter', self::best('hary potter', $words));
        self::assertContains('harry potter', array_map(static fn (SearchRepair $repair): string => $repair->text, SearchTypingMistakes::repairs('harry poter', $words)));
        self::assertSame('eiffel tower', self::best('eifel tower', $words));

        // It may be right as it is: "pott" is kept beside the repaired word
        self::assertSame(['harry pott'], array_map(static fn (SearchRepair $repair): string => $repair->text, SearchTypingMistakes::repairs('hary pott', $words)));
        // Never beside an unknown word, and one mistake only
        self::assertSame([], SearchTypingMistakes::repairs('hary zzzzz', $words));
        self::assertSame([], SearchTypingMistakes::repairs('red castorl', $words));
    }

    public function testTheRepairThatIsShown(): void
    {
        // The other words decide: the text that finds the most, of those with the fewest mistakes
        $repairs = [new SearchRepair('harry poster', 1, 90), new SearchRepair('harry potter', 1, 40), new SearchRepair('harry pottery', 2, 99)];
        self::assertSame(1, SearchTypingMistakes::best($repairs, [1, 40, 99]));
        self::assertSame(2, SearchTypingMistakes::best($repairs, [0, 0, 1]));
        self::assertNull(SearchTypingMistakes::best($repairs, [0, 0, 0]));

        // A word alone: the word of the most puzzles, although every "Ravensburger" holds "ravensburg"
        $repairs = SearchTypingMistakes::repairs('ravensburgr', SearchWordList::fromCounts(self::PUZZLES));
        self::assertSame(['ravensburger', 'ravensburg'], array_map(static fn (SearchRepair $repair): string => $repair->text, $repairs));
        self::assertSame(0, SearchTypingMistakes::best($repairs, [5000, 5006]));
    }

    public function testSeveralNearWordsAreSeveralRepairsBestFirst(): void
    {
        $words = SearchWordList::fromCounts(self::PUZZLES);

        // "potter" is not first: which text stands in a name is the caller's question
        self::assertEquals([
            new SearchRepair('harry potter', 1, 40),
            new SearchRepair('harry poster', 1, 30),
            new SearchRepair('harry poker', 1, 12),
        ], SearchTypingMistakes::repairs('harry poter', $words));

        $words = SearchWordList::fromCounts(['stone' => 9, 'store' => 8, 'stole' => 7, 'stove' => 6, 'house' => 5, 'horse' => 4, 'hoise' => 3]);
        $repairs = SearchTypingMistakes::repairs('stoqe hoese', $words);

        self::assertCount(SearchTypingMistakes::MAX_REPAIRS, $repairs);
        self::assertSame('stole house', $repairs[0]->text);
        self::assertSame(2, $repairs[0]->edits);
    }

    private static function best(string $typed, SearchWordList $words): null|string
    {
        return (SearchTypingMistakes::repairs($typed, $words)[0] ?? null)?->text;
    }
}
