<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use LogicException;
use Transliterator;

/**
 * The one fold of puzzle text for search (docs/features/puzzle-names/README.md, "Search"): the stored search keys
 * (PuzzleSearchKeys) and the typed query go through it, Postgres never folds puzzle text, so the two cannot disagree.
 *
 * Apostrophes go first - "Where's", "Where’s", "Where´s" and "Wheres" are one name. Then NFKC (full-width `％＿＼４`
 * become ASCII before anything is escaped, ligatures and half-width katakana are normalised), Latin letters to ASCII
 * (Łódź → lodz, Straße → strasse), lower case. Other scripts stay as they are. Control and format characters go, and
 * so does a combining mark with no letter to sit on (NFKC turns spacing accents like `˘` into a space and the mark).
 * Every whitespace run becomes one space: a folded text never holds a newline, which is what separates the lines of
 * a search key.
 */
readonly final class SearchText
{
    /**
     * Bump whenever fold() or the format of the stored keys (PuzzleSearchKeys) changes, then run
     * myspeedpuzzling:rebuild-puzzle-search-keys. Informational - printed by the command, never stored or compared.
     * 3: brand codes with and without the EAN's check digit (BrandCodeCheckDigit).
     * 4: the apostrophe key `search_names_apostrophes` (foldKeepingApostrophes()).
     * 5: the punctuation key `search_names_loose` (punctuationVariants()).
     */
    public const int VERSION = 5;

    /**
     * Punctuation: anything that is no letter, number, mark (Thai, Devanagari vowels) or space
     */
    private const string PUNCTUATION = '/[^\p{L}\p{N}\p{M} ]+/u';

    private const string RULES = 'NFKC; [:Latin:] Latin-ASCII; Lower(); NFC';

    // Apostrophes and what is typed for one: ' ` ´ ʹ ʼ ‘ ’ ‛ ′ and the full-width ＇
    private const string APOSTROPHES = "/['`\u{00B4}\u{02B9}\u{02BC}\u{2018}\u{2019}\u{201B}\u{2032}\u{FF07}]+/u";

    public static function fold(string $text): string
    {
        return self::foldWith($text, '');
    }

    /**
     * Texts to search in as one key: each folded, a line each, what is empty left out
     *
     * @param array<null|string> $texts
     */
    public static function lines(array $texts): string
    {
        $lines = array_filter(array_map(static fn (null|string $text): string => self::fold($text ?? ''), $texts), static fn (string $line): bool => $line !== '');

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * The fold with every apostrophe kept as one plain `'` ("Cat’s" → "cat's") - only to rank a name that holds the
     * typed apostrophe above names that merely fold alike ("Cats"); what matches is decided by fold() alone.
     */
    public static function foldKeepingApostrophes(string $text): string
    {
        return self::foldWith($text, "'");
    }

    private static function foldWith(string $text, string $apostrophe): string
    {
        // Before NFKC, which turns ´ into a space and a combining accent - and again after it (ŉ becomes ʼn)
        $folded = preg_replace(self::APOSTROPHES, $apostrophe, mb_scrub($text, 'UTF-8')) ?? '';
        $folded = self::transliterator()->transliterate($folded);

        if ($folded === false) {
            throw new LogicException('The search fold failed: ' . self::transliterator()->getErrorMessage());
        }

        $folded = preg_replace(self::APOSTROPHES, $apostrophe, $folded) ?? '';

        // Whitespace first (tabs and newlines are control characters too), then whatever control or format
        // character is left (zero-width spaces, soft hyphens, direction marks), then a combining mark that has no
        // letter before it - at the start or after a space
        $folded = preg_replace('/[\s\p{Z}]+/u', ' ', $folded) ?? '';
        $folded = preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $folded) ?? '';
        $folded = preg_replace('/(^| )\p{M}+/u', '$1', $folded) ?? '';
        $folded = preg_replace('/ {2,}/', ' ', $folded) ?? '';

        return trim($folded, ' ');
    }

    /**
     * A folded text as typed without its punctuation, two ways: each run of punctuation a space ("spider-man" →
     * "spider man", "time: 10:30" → "time 10 30") and dropped ("spiderman", "time 1030"); spaces collapsed, the
     * text itself and empty ones left out - [] for a text without punctuation. The punctuation key holds these of
     * every name (PuzzleSearchKeys::looseNames()) and a typed text is tried with them too, so "spiderman",
     * "spider man" and "Spider–Man" all find "Spider-Man", and "mr. bean" finds "Mr Bean".
     *
     * @return list<string>
     */
    public static function punctuationVariants(string $folded): array
    {
        if (preg_match(self::PUNCTUATION, $folded) !== 1) {
            return [];
        }

        $variants = [];

        foreach ([' ', ''] as $replacement) {
            $variant = trim(preg_replace('/ {2,}/', ' ', preg_replace(self::PUNCTUATION, $replacement, $folded) ?? '') ?? '', ' ');

            if ($variant !== '' && $variant !== $folded) {
                $variants[] = $variant;
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * The `loose` field of the pickers' options (puzzles, brands): names without their punctuation, a line each. The names as
     * written - Tom Select folds case and accents itself, and folding thousands of names would cost a list ~100 ms.
     *
     * @param list<string> $names
     */
    public static function withoutPunctuation(array $names): string
    {
        return implode("\n", array_unique(array_merge(...array_map(self::punctuationVariants(...), $names))));
    }

    /**
     * Whether a folded name holds the folded query the way the search finds it: as it is, or with the punctuation of
     * either side spaced or dropped (punctuationVariants()) - the "Matched: …" line asks this.
     */
    public static function foldedContains(string $foldedText, string $foldedQuery): bool
    {
        if ($foldedQuery === '') {
            return false;
        }

        $texts = [$foldedText, ...self::punctuationVariants($foldedText)];
        $queries = [$foldedQuery, ...self::punctuationVariants($foldedQuery)];

        foreach ($texts as $text) {
            foreach ($queries as $query) {
                if (str_contains($text, $query)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A code as the `c:` lines of the code key hold it and a typed code is compared: folded, letters and digits only
     * ("12 002 028", "RB-500" → "12002028", "rb500").
     */
    public static function code(string $code): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', self::fold($code)) ?? '';
    }

    private static function transliterator(): Transliterator
    {
        static $transliterator;

        if ($transliterator instanceof Transliterator === false) {
            $transliterator = Transliterator::create(self::RULES)
                ?? throw new LogicException('The ICU transliterator "' . self::RULES . '" is not available.');
        }

        return $transliterator;
    }
}
