<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The words puzzles, brands and artists are found by, each with the number of puzzles holding it
 * (docs/features/site-search.md, "Typing mistakes"). Only words of the letters a-z after SearchText::fold(): one byte
 * a letter, so PHP's levenshtein() and offsets are right. Built by GetSearchWords, kept by SearchWords.
 */
readonly final class SearchWordList
{
    /**
     * @param array<int, array<string, int>> $puzzlesByWord by the words' length
     */
    private function __construct(
        private array $puzzlesByWord,
    ) {
    }

    /**
     * @param array<int|string, int> $puzzles the number of puzzles by word; anything but a-z is left out (PHP makes a key of
     *     digits an integer)
     */
    public static function fromCounts(array $puzzles): self
    {
        $byLength = [];

        foreach ($puzzles as $word => $count) {
            if (is_string($word) && preg_match('/^[a-z]+$/D', $word) === 1) {
                $byLength[strlen($word)][$word] = $count;
            }
        }

        return new self($byLength);
    }

    /**
     * The words of a folded text the list can hold.
     *
     * @return list<string>
     */
    public static function wordsOf(string $folded, int $minLength): array
    {
        $words = preg_split('/[^\p{L}\p{N}\p{M}]+/u', $folded, flags: PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter(
            $words === false ? [] : $words,
            static fn (string $word): bool => strlen($word) >= $minLength && preg_match('/^[a-z]+$/D', $word) === 1,
        )));
    }

    public function count(): int
    {
        return array_sum(array_map(count(...), $this->puzzlesByWord));
    }

    public function puzzlesWith(string $word): int
    {
        return $this->puzzlesByWord[strlen($word)][$word] ?? 0;
    }

    /**
     * Whether the text is a listed word or a part of one - the start of a word somebody is still typing too.
     */
    public function knows(string $text): bool
    {
        foreach ($this->puzzlesByWord as $length => $words) {
            // One search in the joined words is far quicker than one per word
            if ($length >= strlen($text) && str_contains(implode("\n", array_keys($words)), $text)) {
                return true;
            }
        }

        return false;
    }

    public function startsAWord(string $text): bool
    {
        foreach ($this->puzzlesByWord as $length => $words) {
            if ($length >= strlen($text) && str_contains("\n" . implode("\n", array_keys($words)), "\n" . $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The listed words at most $maxEdits typing mistakes away (editDistance()), nearest first, then the most puzzles.
     *
     * Another first letter is another word (bear, pear), not a mistake; a first letter that is missing, extra or
     * swapped with the second is one - as the only mistake in the word.
     *
     * @return list<SearchWordMatch>
     */
    public function near(string $word, int $maxEdits, int $minPuzzles, int $limit): array
    {
        $length = strlen($word);
        $matches = [];

        for ($candidateLength = max(1, $length - $maxEdits); $candidateLength <= $length + $maxEdits; $candidateLength++) {
            foreach ($this->puzzlesByWord[$candidateLength] ?? [] as $candidate => $puzzles) {
                // levenshtein() is quick but counts a swap of two neighbours as two edits: it only sifts
                if ($puzzles < $minPuzzles || levenshtein($word, $candidate) > 2 * $maxEdits) {
                    continue;
                }

                $edits = self::editDistance($word, $candidate);

                if ($edits > $maxEdits || ($candidate[0] !== $word[0] && self::isFirstLetterMistake($word, $candidate, $edits) === false)) {
                    continue;
                }

                $matches[] = new SearchWordMatch($candidate, $edits, $puzzles);
            }
        }

        usort($matches, static fn (SearchWordMatch $a, SearchWordMatch $b): int
            => [$a->edits, -$a->puzzles, $a->word] <=> [$b->edits, -$b->puzzles, $b->word]);

        return array_slice($matches, 0, $limit);
    }

    /**
     * Letters missing, extra, replaced, or swapped with their neighbour (one mistake each) between two a-z words.
     */
    public static function editDistance(string $a, string $b): int
    {
        $beforeLast = [];
        $last = range(0, strlen($b));

        for ($i = 1; $i <= strlen($a); $i++) {
            $row = [$i];

            for ($j = 1; $j <= strlen($b); $j++) {
                $row[$j] = min(
                    $last[$j] + 1,
                    $row[$j - 1] + 1,
                    $last[$j - 1] + ($a[$i - 1] === $b[$j - 1] ? 0 : 1),
                );

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $row[$j] = min($row[$j], $beforeLast[$j - 2] + 1);
                }
            }

            $beforeLast = $last;
            $last = $row;
        }

        return $last[strlen($b)];
    }

    private static function isFirstLetterMistake(string $word, string $candidate, int $edits): bool
    {
        if ($edits !== 1) {
            return false;
        }

        return strlen($word) !== strlen($candidate)
            || substr($word, 0, 2) === strrev(substr($candidate, 0, 2));
    }
}
