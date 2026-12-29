<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The typed words in any order, all of them in one name of the puzzle: "night starry" finds "Starry Night"
 * (docs/features/puzzle-names/README.md, "Search"). Each word whole or as the start of a word. Only for a text of
 * MIN_WORDS to MAX_WORDS words, and only when Services\PuzzleTextSearch found nothing (Services\PuzzleSearchFallback) - so it never
 * mixes with what the text finds as it was typed.
 *
 * The same three methods as PuzzleTextSearch, for SearchPuzzle.
 */
readonly final class PuzzleWordsInAnyOrder
{
    public const int MIN_WORDS = 2;
    public const int MAX_WORDS = 5;

    /**
     * @param list<string> $words folded, letters and digits only - nothing in them to escape in a LIKE
     */
    private function __construct(
        private array $words,
    ) {
    }

    /**
     * Null when the text is no search by words: a single one, or more than anybody types of a name
     */
    public static function fromUserInput(string $search): null|self
    {
        $words = preg_split('/[^\p{L}\p{N}\p{M}]+/u', SearchText::fold($search), flags: PREG_SPLIT_NO_EMPTY);
        $words = $words === false ? [] : array_values(array_unique($words));

        return count($words) >= self::MIN_WORDS && count($words) <= self::MAX_WORDS ? new self($words) : null;
    }

    public function condition(string $alias): string
    {
        // The trigram indexes find the puzzles holding every word somewhere, the lines of those few are read one by one
        $tests = [];

        foreach (array_keys($this->words) as $index) {
            $tests[] = "({$alias}.search_names LIKE :ptsAnyWord{$index} OR {$alias}.search_names LIKE :ptsAnyFirst{$index}"
                . " OR {$alias}.search_names_loose LIKE :ptsAnyWord{$index} OR {$alias}.search_names_loose LIKE :ptsAnyFirst{$index})";
        }

        return '(' . implode(' AND ', $tests) . ' AND ' . $this->oneNameHolds($alias, 'ptsAnyWord') . ')';
    }

    /**
     * For `ORDER BY … DESC`: a name holding every word whole before one where a word only starts with a typed one
     */
    public function score(string $alias): string
    {
        return 'CASE WHEN ' . $this->oneNameHolds($alias, 'ptsAnyWhole') . ' THEN 1 ELSE 0 END';
    }

    /**
     * @return array<string, string>
     */
    public function parameters(): array
    {
        $parameters = [];

        foreach ($this->words as $index => $word) {
            $parameters["ptsAnyWord{$index}"] = '% ' . $word . '%';
            $parameters["ptsAnyFirst{$index}"] = "%\n" . $word . '%';
            $parameters["ptsAnyWhole{$index}"] = '% ' . $word . ' %';
        }

        return $parameters;
    }

    /**
     * One name, never several of them together: a word of the English name and one of the German name is no match
     */
    private function oneNameHolds(string $alias, string $parameter): string
    {
        $words = array_map(
            static fn (int $index): string => "' ' || pts_line || ' ' LIKE :{$parameter}{$index}",
            array_keys($this->words),
        );

        return "EXISTS (SELECT 1 FROM unnest(string_to_array({$alias}.search_names || COALESCE({$alias}.search_names_loose, ''), E'\\n')) AS pts_line"
            . ' WHERE ' . implode(' AND ', $words) . ')';
    }
}
