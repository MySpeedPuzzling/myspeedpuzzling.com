<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which words of a search that found nothing are typing mistakes, and what was probably meant
 * (docs/features/site-search.md, "Typing mistakes"): "harry poter" → "harry potter". Every limit of the rule is here.
 *
 * A word is unknown when it is no part of any listed word. Without an unknown one, a text of several words may still hold
 * a doubtful one: only a part of listed words ("hary" is in "zachary"), or a word of a single puzzle. It may be right as
 * it is, so it is replaced by a word one mistake away or kept. A word still being typed ("harry pott") is doubtful too,
 * but such a text finds its puzzles by itself and never comes here.
 *
 * Short words, words with a digit (piece counts, codes, barcodes) and other scripts are left as typed; one of them wrong
 * is a search without a repair. What comes out are suggestions, best first: near words are often several ("poter":
 * potter, poster, porter), the other words decide which text stands in a name.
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

    /** More unknown (or doubtful) words is a name we do not have, not typing mistakes */
    public const int MAX_MISTYPED_WORDS = 2;

    public const int MATCHES_PER_WORD = 3;
    /** Each one is a search to count */
    public const int MAX_REPAIRS = 3;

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

        $unknown = [];
        $doubtful = [];

        foreach ($found[0] as $position => [$word, $offset]) {
            if (preg_match('/^[a-z]{' . self::MIN_LETTERS . ',}$/D', $word) !== 1) {
                continue;
            }

            if ($words->knows($word) === false) {
                $unknown[$offset] = $word;
            } elseif ($count > 1 && self::isDoubtful($word, isLast: $position === $count - 1, words: $words)) {
                $doubtful[$offset] = $word;
            }
        }

        $mistyped = $unknown !== [] ? $unknown : $doubtful;

        if ($mistyped === [] || count($mistyped) > self::MAX_MISTYPED_WORDS) {
            return [];
        }

        $repairs = [new SearchRepair($folded, 0, PHP_INT_MAX)];

        // From the last word to the first, so that the offsets of the words before stay right
        foreach (array_reverse($mistyped, true) as $offset => $word) {
            $matches = $unknown !== []
                ? self::matches($word, $words, isLoneWord: $count === 1)
                : [
                    new SearchWordMatch($word, 0, PHP_INT_MAX),
                    ...$words->near($word, 1, self::MIN_PUZZLES, self::MATCHES_PER_WORD),
                ];
            $next = [];

            // An unknown word without a near one leaves none: the text finds nothing, whatever the other words become
            foreach ($repairs as $repair) {
                foreach ($matches as $match) {
                    $next[] = new SearchRepair(
                        substr_replace($repair->text, $match->word, $offset, strlen($word)),
                        $repair->edits + $match->edits,
                        min($repair->puzzles, $match->puzzles),
                    );
                }
            }

            $repairs = $next;
        }

        // Every doubtful word kept is the typed text again
        $repairs = array_values(array_filter($repairs, static fn (SearchRepair $repair): bool => $repair->edits > 0));

        usort($repairs, static fn (SearchRepair $a, SearchRepair $b): int
            => [$a->edits, -$a->puzzles, $a->text] <=> [$b->edits, -$b->puzzles, $b->text]);

        return array_slice($repairs, 0, self::MAX_REPAIRS);
    }

    /**
     * Which of the repairs to show, by how many puzzles each of them finds (in the order of repairs()): the fewest mistakes,
     * then the text that finds the most - the other words make the choice. For a word alone the most puzzles in the list,
     * not in the search: a search for "ravensburg" finds every "Ravensburger" too.
     *
     * @param list<SearchRepair> $repairs
     * @param list<int> $found
     */
    public static function best(array $repairs, array $found): null|int
    {
        $best = null;

        foreach ($repairs as $index => $repair) {
            if (($found[$index] ?? 0) === 0) {
                continue;
            }

            if ($best === null) {
                $best = $index;

                if (preg_match('/^[a-z]+$/D', $repair->text) === 1) {
                    break;
                }
            } elseif ($repair->edits === $repairs[$best]->edits && $found[$index] > $found[$best]) {
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * A listed word, or a part of one, that may still be a typing mistake. Three kinds, each of them can go by itself.
     */
    private static function isDoubtful(string $word, bool $isLast, SearchWordList $words): bool
    {
        $puzzles = $words->puzzlesWith($word);
        // "harry poter", when a listed word starts with "poter"
        $isHalfTyped = $puzzles === 0 && $isLast && $words->startsAWord($word);
        // "hary potter": "hary" is in "zachary"
        $isPartOfOthers = $puzzles === 0 && $isHalfTyped === false;
        // Maybe a typing mistake of the catalogue itself
        $isOfOnePuzzle = $puzzles > 0 && $puzzles < self::MIN_PUZZLES;

        return $isHalfTyped || $isPartOfOthers || $isOfOnePuzzle;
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
