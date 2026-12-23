<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\SearchHighlighter;
use PHPUnit\Framework\TestCase;

final class SearchHighlighterTest extends TestCase
{
    #[DataProvider('provideTestHighlightData')]
    public function testHighlight(null|int|string $text, string $search, string $expected): void
    {
        $highlighter = new SearchHighlighter();

        $this->assertSame($expected, $highlighter->highlight($text, $search));
    }

    /**
     * @return \Generator<array{null|int|string, string, string}>
     */
    public static function provideTestHighlightData(): \Generator
    {
        yield ['', '', ''];
        yield [null, 'are', ''];
        yield [1234, 'are', '1234'];
        yield [1234, '23', '1<span class="search-highlight">23</span>4'];
        yield ['Karen', 'are', 'K<span class="search-highlight">are</span>n'];
        yield ['KAREN', 'are', 'K<span class="search-highlight">ARE</span>N'];
        yield ['karen', 'ARE', 'k<span class="search-highlight">are</span>n'];
        yield ['Karen Puzzle', 'kar puz', '<span class="search-highlight">Kar</span>en <span class="search-highlight">Puz</span>zle'];
        yield ['KAREN PUZZLE', 'kar puz', '<span class="search-highlight">KAR</span>EN <span class="search-highlight">PUZ</span>ZLE'];
        yield ['karen puzzle', 'kAR pUZ', '<span class="search-highlight">kar</span>en <span class="search-highlight">puz</span>zle'];
        yield ['Summer Time', 'summer time 500', '<span class="search-highlight">Summer</span> <span class="search-highlight">Time</span>'];
        yield ['37533', 'summer time 37533', '<span class="search-highlight">37533</span>'];
        yield ['Trňas', 'trn', '<span class="search-highlight">Trň</span>as'];
        yield ['Paní Trňasová', 'ani trn', 'P<span class="search-highlight">aní Trň</span>asová'];
        yield ['Pani Trnasova', 'aní trň', 'P<span class="search-highlight">ani Trn</span>asova'];
        yield ['Home Home', 'ho h', '<span class="search-highlight">Ho</span>me <span class="search-highlight">Ho</span>me'];
        // Compared through the search's fold: apostrophes, ß and ligatures ignored, the marks on the characters as written
        yield ["Cat's Got Mail", 'Cats got', '<span class="search-highlight">Cat&#039;s Got</span> Mail'];
        yield ['Cats Got Mail', "Cat's g", '<span class="search-highlight">Cats G</span>ot Mail'];
        yield ["Cat's Got Mail", "Cat's g", '<span class="search-highlight">Cat&#039;s G</span>ot Mail'];
        yield ["Cat’s Got Mail", "cat's", '<span class="search-highlight">Cat’s</span> Got Mail'];
        yield ['Cats', "Cat's", '<span class="search-highlight">Cats</span>'];
        yield ["Cat's Cradle", 'cat', '<span class="search-highlight">Cat</span>&#039;s Cradle'];
        yield ['Straße', 'strasse', '<span class="search-highlight">Straße</span>'];
        yield ['Łódź at night', 'lodz', '<span class="search-highlight">Łódź</span> at night'];
        yield ['Ünïcode  spaces', 'unicode spa', '<span class="search-highlight">Ünïcode  spa</span>ces'];
        // Scripts whose letters carry marks: folded per character with its marks, never a mark on its own
        yield ['สวัสดี ครับ', 'สวัสดี', '<span class="search-highlight">สวัสดี</span> ครับ'];
        yield ['नमस्ते दुनिया', 'नमस्ते', '<span class="search-highlight">नमस्ते</span> दुनिया'];
        yield ['שָׁלוֹם', 'שָׁלוֹם', '<span class="search-highlight">שָׁלוֹם</span>'];
        // The whole query where the text holds it - never each short word anywhere ("g" in "Salvage Hunting")
        yield ['Crazy Cats Go Salvage Hunting', "Cat's g", 'Crazy <span class="search-highlight">Cats G</span>o Salvage Hunting'];
        yield ['Bring Your Own Puzzle', "Cat's g", 'Bring Your Own Puzzle'];
        // The punctuation of either side spaced or dropped, as the search finds it
        yield ['Spider-Man', 'spiderman', '<span class="search-highlight">Spider-Man</span>'];
        yield ['Spider-Man: Homecoming', 'spider man home', '<span class="search-highlight">Spider-Man: Home</span>coming'];
        yield ['Mr. Bean: Holiday', 'mr bean holiday', '<span class="search-highlight">Mr. Bean: Holiday</span>'];
        yield ['Mr Bean', 'mr. bean', '<span class="search-highlight">Mr Bean</span>'];
        yield ['Spider-Man', 'spider–man', '<span class="search-highlight">Spider-Man</span>'];
        yield ['Time: 10:30', 'time 1030', '<span class="search-highlight">Time: 10:30</span>'];
        // Word by word when the text does not hold the whole query: 3+ characters anywhere, shorter at a word start
        yield ['Puzzle Moment: Parrot', 'parrot moment', 'Puzzle <span class="search-highlight">Moment</span>: <span class="search-highlight">Parrot</span>'];
        yield ['Wildcats Galore', 'cats g', 'Wild<span class="search-highlight">cats G</span>alore'];
        yield ['Wildcats Galore', 'cats x g', 'Wild<span class="search-highlight">cats</span> <span class="search-highlight">G</span>alore'];
        yield ['Spider-Man', 'spider-m', '<span class="search-highlight">Spider-M</span>an'];
        yield ['100% Cotton & Co.', '100% cotton &', '<span class="search-highlight">100% Cotton &amp;</span> Co.'];
        // Registered as HTML-safe in Twig: the text around the match is escaped too, not only the match
        yield ['<b>Jan</b> & co', 'jan', '&lt;b&gt;<span class="search-highlight">Jan</span>&lt;/b&gt; &amp; co'];
        yield ['<img src=x onerror=alert(1)>', 'zzz', '&lt;img src=x onerror=alert(1)&gt;'];
        yield ['<i>Ann</i>', '', '&lt;i&gt;Ann&lt;/i&gt;'];
    }
}
