<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Every run of `$words` neighbouring words of a typed search as Postgres regexes of the names key (one line per name).
 * "summer time 500" is no name, its two-word run "summer time" is - so the puzzle named so comes before "Time for
 * Summer" (PuzzleTextSearch::score()).
 */
readonly final class PuzzleSearchStretch
{
    private function __construct(
        public int $words,
        /** One of the runs is a whole name */
        public string $wholeName,
        /** A name holds one of the runs as whole words */
        public string $wholeWords,
        /** A name holds one of the runs */
        public string $contains,
    ) {
    }

    /**
     * @param list<string> $phrases folded; each starts and ends with a letter or digit
     */
    public static function anyOf(int $words, array $phrases): self
    {
        // preg_quote: see PuzzleSearchQuery::wholeWordPattern()
        $any = '(' . implode('|', array_map(static fn (string $phrase): string => preg_quote($phrase), $phrases)) . ')';

        return new self(
            words: $words,
            wholeName: "\n" . $any . "\n",
            wholeWords: '(^|[^[:alnum:]])' . $any . '($|[^[:alnum:]])',
            contains: $any,
        );
    }
}
