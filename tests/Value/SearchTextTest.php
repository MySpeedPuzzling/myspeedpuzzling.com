<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SearchText;

final class SearchTextTest extends TestCase
{
    #[DataProvider('folds')]
    public function testFold(string $text, string $expected): void
    {
        self::assertSame($expected, SearchText::fold($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function folds(): iterable
    {
        yield 'Polish' => ['Łódź', 'lodz'];
        yield 'German sharp s' => ['Straße', 'strasse'];
        yield 'capital sharp s' => ['GROẞE', 'grosse'];
        yield 'Danish' => ['Ørsted', 'orsted'];
        yield 'Czech' => ['Kouzelná Zahrada', 'kouzelna zahrada'];
        yield 'French' => ['Cœur à Paris', 'coeur a paris'];
        yield 'decomposed accents' => ["Kouzelna\u{0301}", 'kouzelna'];
        yield 'ligature' => ['ﬁsh', 'fish'];
        yield 'full-width wildcards and digits before any escaping' => ['％＿＼４Ａ', '%_\\4a'];
        yield 'half-width katakana' => ['ｶﾀｶﾅ', 'カタカナ'];
        yield 'Japanese kept' => ['猫の時間', '猫の時間'];
        yield 'Cyrillic kept, lower case' => ['Москва', 'москва'];
        yield 'Greek kept, lower case' => ['ΑΘΗΝΑ', 'αθηνα'];
        yield 'tabs, newlines and double spaces' => ["  Sea\t\tshells \n\r of   Bali  ", 'sea shells of bali'];
        yield 'no-break and ideographic spaces' => ["Sea\u{00A0}shells\u{3000}x", 'sea shells x'];
        yield 'zero-width and soft hyphen removed' => ["Sea\u{200B}shells\u{00AD}!", 'seashells!'];
        yield 'control characters removed' => ["A\u{0000}B\u{0007}C", 'abc'];
        yield 'punctuation kept' => ['Wasgij? Mystery #12: Café', 'wasgij? mystery #12: cafe'];
        yield 'empty string' => ['', ''];
        yield 'only whitespace' => [" \t\n ", ''];
        yield 'invalid UTF-8 does not fail' => ["Caf\xE9", 'caf?'];
        yield 'straight apostrophe removed' => ["Where's Wally?", 'wheres wally?'];
        yield 'acute accent used as apostrophe removed, not left as a stray mark' => ['Where´s Wally?', 'wheres wally?'];
        yield 'curly apostrophes removed' => ['Peggy’s Riverside 1970‘s', 'peggys riverside 1970s'];
        yield 'every apostrophe look-alike removed' => ["O`Ne\u{02BC}il\u{02B9}l \u{201B}n\u{2032} ＇t", 'oneill n t'];
        yield 'apostrophe that NFKC makes removed' => ['ŉ', 'n'];
        yield 'spacing accents leave a space, never a mark without a letter' => ['a˘b a˚b a˜b a¨b a¯b a¸b a˝b', 'a b a b a b a b a b a b a b'];
        yield 'combining mark at the start or after a space removed' => ["\u{0301}mark x \u{0308}\u{0301}y e\u{0301}", 'mark x y e'];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('punctuationVariants')]
    public function testPunctuationVariants(string $folded, array $expected): void
    {
        self::assertSame($expected, SearchText::punctuationVariants($folded));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function punctuationVariants(): iterable
    {
        yield 'hyphen: spaced and dropped' => ['spider-man', ['spider man', 'spiderman']];
        yield 'dot and colon next to spaces give one variant' => ['mr. bean: holiday', ['mr bean holiday']];
        yield 'ampersand between spaces' => ['rock & roll', ['rock roll']];
        yield 'digits' => ['time: 10:30', ['time 10 30', 'time 1030']];
        yield 'en dash and brackets' => ['rome (italy) – night', ['rome italy night']];
        yield 'no punctuation' => ['cats got mail', []];
        yield 'only punctuation' => ['%!&', []];
        yield 'trailing punctuation' => ['wow!', ['wow']];
        yield 'Thai and Devanagari marks are no punctuation' => ['สวัสดี-नमस्ते', ['สวัสดี नमस्ते', 'สวัสดีनमस्ते']];
        yield 'Japanese punctuation' => ['猫の時間・夜', ['猫の時間 夜', '猫の時間夜']];
    }

    #[DataProvider('foldedContains')]
    public function testFoldedContains(string $text, string $query, bool $expected): void
    {
        self::assertSame($expected, SearchText::foldedContains($text, $query));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function foldedContains(): iterable
    {
        yield 'as typed' => ['spider-man', 'der-m', true];
        yield 'the name without its punctuation' => ['spider-man', 'spiderman', true];
        yield 'the name spaced' => ['mr. bean: holiday', 'mr bean holiday', true];
        yield 'the query without its punctuation' => ['mr bean', 'mr. bean', true];
        yield 'other punctuation on both sides' => ['spider-man', 'spider–man', true];
        yield 'not there' => ['spider-man', 'batman', false];
        yield 'nothing typed' => ['spider-man', '', false];
    }

    public function testFoldedTextNeverHoldsANewline(): void
    {
        self::assertStringNotContainsString("\n", SearchText::fold("First line\nSecond line\u{2028}Third\u{2029}"));
    }

    public function testLinesToSearchIn(): void
    {
        self::assertSame("top shelf left\nzoe\n", SearchText::lines(["Top shelf\nLeft", null, ' ', 'Zoë']));
        self::assertSame('', SearchText::lines([null, '']));
    }

    public function testFoldIsIdempotent(): void
    {
        $once = SearchText::fold('Straße ﬁsh Łódź ｶﾀｶﾅ ％Ａ Where´s ˘x');

        self::assertSame($once, SearchText::fold($once));
    }
}
