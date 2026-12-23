<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What of a typed puzzle search is the puzzle's brand - the puzzle list marks it there (docs/features/puzzle-search-filters.md
 * "The brand on the card"). A word is the brand by the rules of the search (PuzzleTextSearch::wordsTest()): the start of a
 * word of its name or of the name written as one word ("cobblehill"), 1-2 letters only a whole word. "the" and "puzzle" are
 * no brand on their own, they are marked along with a word that is.
 */
final class SearchMatchedBrand
{
    /**
     * The text to mark in the brand (`highlight()`), null when nothing typed names it.
     */
    public static function marked(null|string $brand, null|string $search): null|string
    {
        $query = PuzzleSearchQuery::fromUserInput($search);
        $name = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', SearchText::fold($brand ?? '')) ?? '');

        if ($brand === null || $name === '' || $query->isEmpty()) {
            return null;
        }

        $matched = [];
        $namesTheBrand = false;
        $isWrittenAsOneWord = false;

        foreach ($query->words->words ?? [PuzzleSearchWord::of($query->folded)] as $word) {
            $text = SearchText::code($word->text);

            // "500" of "500 pieces" is the piece count and nothing else
            if ($text === '' || $word->brandWord === null) {
                continue;
            }

            $isWord = str_contains(" {$name} ", $word->brandStart === null ? " {$text} " : " {$text}");
            $isStart = $word->brandStart !== null && str_starts_with(str_replace(' ', '', $name), $text);

            if ($isWord === false && $isStart === false) {
                continue;
            }

            $matched[] = $word->text;
            $namesTheBrand = $namesTheBrand || $word->namesABrand();
            $isWrittenAsOneWord = $isWrittenAsOneWord || $isWord === false;
        }

        if ($namesTheBrand === false) {
            return null;
        }

        // "cobblehill" is nowhere in "Cobble Hill" to be marked
        return $isWrittenAsOneWord ? $brand : implode(' ', $matched);
    }
}
