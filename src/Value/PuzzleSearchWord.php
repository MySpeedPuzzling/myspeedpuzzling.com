<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One word of a typed puzzle search ("summer", "500", "trefl") as the patterns it may match a puzzle by: a name, the
 * brand, the piece count, a code or an artist - docs/features/puzzle-names/README.md "Word by word". Built by
 * PuzzleSearchWords, put into SQL by PuzzleTextSearch.
 */
readonly final class PuzzleSearchWord
{
    /** A shorter word matches only where a word of a name starts with it: "of" is no part of "sofa" here */
    private const int MIN_CONTAINS_LENGTH = 3;

    private const int MAX_PIECES_LENGTH = 5;

    /** In the names of many brands ("The Puzzle Co"): they say no brand on their own */
    private const array GENERIC_BRAND_WORDS = ['the', 'and', 'puzzle', 'puzzles', 'jigsaw', 'jigsaws', 'game', 'games'];

    /**
     * @param list<string> $names
     */
    private function __construct(
        public string $text,
        /** LIKE, any of them: a name (also without its punctuation) holds the word */
        public array $names = [],
        /** LIKE: a word of the brand's name - spaces around every word */
        public null|string $brandWord = null,
        /** LIKE: the brand's name written as one word starts with it ("cobblehill") */
        public null|string $brandStart = null,
        /** The whole number only: the "1" of "wasgij 1" is no start of 1000 pieces */
        public null|int $pieces = null,
        /** LIKE: a whole barcode without leading zeros */
        public null|string $eanExact = null,
        /** LIKE: a whole brand code */
        public null|string $codeExact = null,
        /** LIKE: a part of any code - contains every whole one, so it stands alone */
        public null|string $codePart = null,
        /** LIKE: an artist's name holds the word */
        public null|string $artist = null,
    ) {
    }

    /**
     * "500 pieces": the number is the piece count and nothing else.
     */
    public static function pieces(string $digits): self
    {
        return new self($digits, pieces: (int) $digits);
    }

    /**
     * @param string $text a folded word holding a letter or a digit at both ends
     */
    public static function of(string $text): self
    {
        $length = mb_strlen($text);
        $alnum = SearchText::code($text);
        $isNumber = preg_match('/^[0-9]+$/', $text) === 1;
        $digits = $isNumber ? ltrim($text, '0') : '';
        $codePart = $isNumber ? $digits : $alnum;
        $hasCodePart = mb_strlen($codePart) >= PuzzleSearchQuery::MIN_CODE_PART_LENGTH;
        $names = [];

        foreach ([$text, ...SearchText::punctuationVariants($text)] as $variant) {
            $escaped = addcslashes($variant, '\\%_');
            $names = $length >= self::MIN_CONTAINS_LENGTH
                ? [...$names, '%' . $escaped . '%']
                : [...$names, "%\n" . $escaped . '%', '% ' . $escaped . '%'];
        }

        // Letters and digits only from here on - nothing to escape. A short word is a whole word of the brand's name:
        // "a cat" and "vitamin c" are no search for every brand starting with "a" or "c"
        $startsBrandWord = $length >= self::MIN_CONTAINS_LENGTH;

        return new self(
            text: $text,
            names: $names,
            brandWord: '% ' . $alnum . ($startsBrandWord ? '%' : ' %'),
            brandStart: $startsBrandWord ? $alnum . '%' : null,
            pieces: $digits !== '' && strlen($digits) <= self::MAX_PIECES_LENGTH ? (int) $digits : null,
            eanExact: $digits !== '' && $hasCodePart === false ? '%e:' . $digits . "\n%" : null,
            codeExact: $hasCodePart === false ? '%c:' . $alnum . "\n%" : null,
            codePart: $hasCodePart ? '%' . $codePart . '%' : null,
            artist: $length >= PuzzleSearchQuery::MIN_ARTIST_LENGTH ? '%' . addcslashes($text, '\\%_') . '%' : null,
        );
    }

    /**
     * Whether the brand holding the word makes the text a search for more than a name: "trefl" does, the "the" of
     * "the good" or the "puzzle" of "puzzle 1" only goes along with a word that does
     */
    public function namesABrand(): bool
    {
        return $this->brandStart !== null && in_array($this->text, self::GENERIC_BRAND_WORDS, true) === false;
    }

    /**
     * Whether the word may be a code of the puzzle - "500" of "500 pieces" is none
     */
    public function mayBeCode(): bool
    {
        return $this->codeExact !== null || $this->codePart !== null;
    }
}
