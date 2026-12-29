<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which words of a search that found nothing are typing mistakes, and what was probably meant
 * (docs/features/site-search.md, "Typing mistakes"): "harry poter" → "harry potter". Every limit of the rule is here.
 *
 * A word is mistyped when it is no part of any listed word - so a word still being typed ("harry pott") never is. Short
 * words, words with a digit (piece counts, codes, barcodes) and other scripts are left as typed; one of them wrong is
 * a search without a repair. What comes out are suggestions, best first: near words are often several ("poter": potter,
 * poster, porter), the other words decide which text stands in a name.
 */
final class SearchTypingMistakes
{
    /** Shorter words have too many near ones */
    public const int MIN_LETTERS = 4;

    /** From this many letters on two mistakes, below it one */
    public const int TWO_EDITS_FROM_LETTERS = 8;

    /** A word of a single puzzle may be a typing mistake of the catalogue itself */
    public const int MIN_PUZZLES = 2;

    /** A text of one word has no other word that could refuse a wrong repair: stricter, and one mistake only */
    public const int LONE_WORD_MIN_LETTERS = 5;
    public const int LONE_WORD_MIN_PUZZLES = 5;

    /** More unknown words is a name we do not have, not typing mistakes */
    public const int MAX_MISTYPED_WORDS = 2;

    public const int MATCHES_PER_WORD = 3;
    public const int MAX_REPAIRS = 6;

    /**
     * @return list<SearchRepair> at most MAX_REPAIRS: the fewest mistakes first, then the most puzzles; [] = nothing to repair
     */
    public static function repairs(string $query, SearchWordList $words): array
    {
        // A player's code
        if (str_contains($query, '#')) {
            return [];
        }

        $folded = SearchText::fold($query);
        $count = preg_match_all('/[\p{L}\p{N}\p{M}]+/u', $folded, $found, PREG_OFFSET_CAPTURE);

        if ($count === false || $count === 0 || $count > PuzzleSearchWords::MAX_WORDS) {
            return [];
        }

        $repairs = [new SearchRepair($folded, 0, PHP_INT_MAX)];
        $mistyped = 0;

        // From the last word to the first, so that the offsets of the words before stay right
        foreach (array_reverse($found[0]) as [$word, $offset]) {
            if (preg_match('/^[a-z]{' . self::MIN_LETTERS . ',}$/D', $word) !== 1 || $words->knows($word)) {
                continue;
            }

            $mistyped++;

            if ($mistyped > self::MAX_MISTYPED_WORDS) {
                return [];
            }

            $matches = self::matches($word, $words, isLoneWord: $count === 1);
            $next = [];

            foreach ($repairs as $repair) {
                foreach ($matches as $match) {
                    $next[] = new SearchRepair(
                        substr_replace($repair->text, $match->word, $offset, strlen($word)),
                        $repair->edits + $match->edits,
                        min($repair->puzzles, $match->puzzles),
                    );
                }
            }

            // A mistyped word without a near one: the whole text finds nothing, whatever the other words become
            if ($next === []) {
                return [];
            }

            $repairs = $next;
        }

        if ($mistyped === 0) {
            return [];
        }

        usort($repairs, static fn (SearchRepair $a, SearchRepair $b): int
            => [$a->edits, -$a->puzzles, $a->text] <=> [$b->edits, -$b->puzzles, $b->text]);

        return array_slice($repairs, 0, self::MAX_REPAIRS);
    }

    /**
     * @return list<SearchWordMatch>
     */
    private static function matches(string $word, SearchWordList $words, bool $isLoneWord): array
    {
        if ($isLoneWord) {
            return strlen($word) < self::LONE_WORD_MIN_LETTERS
                ? []
                : $words->near($word, 1, self::LONE_WORD_MIN_PUZZLES, self::MATCHES_PER_WORD);
        }

        return $words->near(
            $word,
            strlen($word) >= self::TWO_EDITS_FROM_LETTERS ? 2 : 1,
            self::MIN_PUZZLES,
            self::MATCHES_PER_WORD,
        );
    }
}
