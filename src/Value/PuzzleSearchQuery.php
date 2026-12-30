<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A typed puzzle search, folded once (SearchText) and turned into the patterns of the stored search keys
 * (PuzzleSearchKeys) - docs/features/puzzle-names/README.md, "Search". PuzzleTextSearch puts them into SQL.
 *
 * The query is folded FIRST and escaped afterwards: a full-width `％＿＼` becomes `%_\` in the fold and is then
 * escaped like the typed one, so it stays a literal. Name patterns match lines of `search_names` (one line per name,
 * a newline before the first and after the last). Code patterns match lines of `search_codes`: `e:` lines are barcode
 * numbers without leading zeros, `c:` lines brand codes of letters and digits only - neither holds a colon after its
 * tag, so `e:`/`c:` in a key always start a line.
 *
 * A pattern is null when the query cannot match that way (and every pattern when nothing was typed).
 */
readonly final class PuzzleSearchQuery
{
    /**
     * A part of a code matches only from 5 letters/digits on: "1000" is a piece count or a name, and as a part of any
     * code it found half of the catalogue. A shorter search matches a whole code only.
     */
    public const int MIN_CODE_PART_LENGTH = 5;

    /**
     * An artist's name is searched from 3 letters on (docs/features/artists/README.md "Search"): one or two letters
     * are in nearly every artist's name, and the puzzles of all of them would be compared with every listed row.
     */
    public const int MIN_ARTIST_LENGTH = 3;

    /**
     * The typed text without its punctuation is tried from 3 characters on: like any 1-2 character pattern it could
     * not use the trigram index, and a typed "a." needs no other spelling.
     */
    public const int MIN_VARIANT_LENGTH = 3;

    private function __construct(
        public string $folded,
        /** LIKE: a name contains it */
        public null|string $namesContains = null,
        /** LIKE: a whole name */
        public null|string $namesWhole = null,
        /** LIKE: a name starts with it */
        public null|string $namesStart = null,
        /** LIKE: a word of a name starts with it */
        public null|string $namesWordStart = null,
        /** Postgres regex: a name holds it as a whole word - not followed or preceded by a letter or digit */
        public null|string $namesWholeWord = null,
        /** LIKE: a whole barcode - the query is a number (digits, spaces, dashes, dots), without leading zeros */
        public null|string $eanExact = null,
        /** LIKE: a whole brand code - the query's letters and digits */
        public null|string $codeExact = null,
        /** LIKE: a part of any code, 5+ letters/digits */
        public null|string $codePart = null,
        /** Literal: the whole barcode line, for the barcode lookup */
        public null|string $eanLine = null,
        /** LIKE: a code line ending with the number, the index part of the barcode lookup */
        public null|string $eanLineEnd = null,
        /** LIKE: an artist's folded name (artist.name_key) contains it - 3+ characters */
        public null|string $artistContains = null,
        /**
         * The query folded with its apostrophes kept ("cat's") - null unless one was typed. Matched against
         * `search_names_apostrophes` for ranking only (PuzzleTextSearch::score()): a name holding the typed apostrophe
         * comes before the ones that merely fold alike ("Cats"); what matches is decided by the patterns above.
         */
        public null|ApostropheNamePatterns $apostrophe = null,
        /**
         * The typed text against the punctuation key (`search_names_loose`: the names without their punctuation) -
         * as typed when it holds none ("spiderman" finds "Spider-Man"), else without its own ("spider–man").
         *
         * @var list<NameLinePatterns>
         */
        public array $looseVariants = [],
        /**
         * The typed text without its punctuation against the names key ("mr. bean" finds "Mr Bean")
         *
         * @var list<NameLinePatterns>
         */
        public array $nameVariants = [],
        /**
         * The typed text word by word, for texts that name a puzzle by its brand, piece count or code too ("summer
         * time 500") - it only adds matches after the ones of the whole text. Null for a text of one word.
         */
        public null|PuzzleSearchWords $words = null,
        /**
         * The whole typed text as the name of a brand - the names it may be, written as one word of letters and digits
         * (PuzzleSearchWord::wholeBrandNames()). Empty when it can be none.
         *
         * @var list<string>
         */
        public array $brandNames = [],
        /** LIKE: the letters of the text in their order, see PuzzleSearchWord::$brandLetters */
        public null|string $brandLetters = null,
    ) {
    }

    public static function fromUserInput(null|string $raw): self
    {
        $folded = SearchText::fold($raw ?? '');

        if ($folded === '') {
            return new self('');
        }

        $escaped = addcslashes($folded, '\\%_');
        $variants = SearchText::punctuationVariants($folded);
        $alnum = preg_replace('/[^\p{L}\p{N}]+/u', '', $folded) ?? '';
        // A barcode number as printed or typed - compared without leading zeros, which scanners and boxes add or drop
        $isNumber = preg_match('/^[0-9 .\-]+$/', $folded) === 1;
        $digits = $isNumber ? ltrim(preg_replace('/[^0-9]+/', '', $folded) ?? '', '0') : '';
        $part = $isNumber ? $digits : $alnum;
        $brandNames = PuzzleSearchWord::of($folded)->wholeBrandNames();

        return new self(
            folded: $folded,
            namesContains: '%' . $escaped . '%',
            namesWhole: "%\n" . $escaped . "\n%",
            namesStart: "%\n" . $escaped . '%',
            namesWordStart: '% ' . $escaped . '%',
            namesWholeWord: self::wholeWordPattern($folded),
            // No newline before the tag (it always starts a line): the trigram index then skips the tag letter, which
            // is in nearly every key
            eanExact: $digits !== '' ? '%e:' . $digits . "\n%" : null,
            codeExact: $alnum !== '' ? '%c:' . $alnum . "\n%" : null,
            codePart: mb_strlen($part) >= self::MIN_CODE_PART_LENGTH ? '%' . $part . '%' : null,
            eanLine: $digits !== '' ? "\ne:" . $digits . "\n" : null,
            eanLineEnd: $digits !== '' ? '%' . $digits . "\n%" : null,
            artistContains: mb_strlen($folded) >= self::MIN_ARTIST_LENGTH ? '%' . $escaped . '%' : null,
            apostrophe: self::apostrophePatterns($raw ?? ''),
            looseVariants: self::variantPatterns($variants === [] ? [$folded] : $variants),
            nameVariants: self::variantPatterns($variants),
            words: PuzzleSearchWords::fromFolded($folded),
            brandNames: $brandNames,
            brandLetters: $brandNames !== [] ? PuzzleSearchWord::lettersInOrder($alnum) : null,
        );
    }

    /**
     * LIKE patterns, any of them finds a box by its names (PuzzleSearchKeys::boxNames()): the typed text as it is and without its
     * punctuation. Empty for one or two letters, like an artist's.
     *
     * @return list<string>
     */
    public function boxContains(): array
    {
        if ($this->artistContains === null) {
            return [];
        }

        $variants = array_map(static fn (NameLinePatterns $patterns): string => $patterns->contains, [...$this->looseVariants, ...$this->nameVariants]);

        return array_values(array_unique([$this->artistContains, ...$variants]));
    }

    /**
     * @param list<string> $texts
     * @return list<NameLinePatterns>
     */
    private static function variantPatterns(array $texts): array
    {
        $texts = array_filter($texts, static fn (string $text): bool => mb_strlen($text) >= self::MIN_VARIANT_LENGTH);

        return array_values(array_map(NameLinePatterns::of(...), $texts));
    }

    private static function apostrophePatterns(string $raw): null|ApostropheNamePatterns
    {
        $folded = SearchText::foldKeepingApostrophes($raw);

        if (str_contains($folded, "'") === false || str_replace("'", '', $folded) === '') {
            return null;
        }

        $escaped = addcslashes($folded, '\\%_');

        return new ApostropheNamePatterns(
            contains: '%' . $escaped . '%',
            whole: "%\n" . $escaped . "\n%",
            start: "%\n" . $escaped . '%',
            wordStart: '% ' . $escaped . '%',
            wholeWord: self::wholeWordPattern($folded),
        );
    }

    /**
     * Whether the whole typed text is the brand's name - its name is then no code of its puzzles, whatever somebody wrote
     * into their brand code field
     */
    public function isBrand(null|string $brandName): bool
    {
        return $brandName !== null && in_array(SearchText::code($brandName), $this->brandNames, true);
    }

    public function isEmpty(): bool
    {
        return $this->folded === '';
    }

    /**
     * "puzzle moment: parrot" holds "parrot" as a whole word, "parrots" does not. A letter or digit at an edge of the
     * query needs anything else (or a line edge - a newline is neither) next to it; a punctuation edge ("100%") needs
     * nothing. preg_quote escapes every non-alphanumeric ARE metacharacter, and a backslash before a non-alphanumeric
     * character is a literal in Postgres' ARE too.
     */
    private static function wholeWordPattern(string $folded): string
    {
        $before = preg_match('/^[\p{L}\p{N}]/u', $folded) === 1 ? '(^|[^[:alnum:]])' : '';
        $after = preg_match('/[\p{L}\p{N}]$/u', $folded) === 1 ? '($|[^[:alnum:]])' : '';

        return $before . preg_quote($folded) . $after;
    }
}
