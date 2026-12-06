<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The typed query folded with its apostrophes kept, as patterns of `search_names_apostrophes` (PuzzleSearchQuery,
 * PuzzleTextSearch::score()) - the same tiers as the name patterns: a whole name, a name or a word of it starting with
 * it (whole word or not), a name containing it.
 */
readonly final class ApostropheNamePatterns
{
    public function __construct(
        /** LIKE: a name contains it */
        public string $contains,
        /** LIKE: a whole name */
        public string $whole,
        /** LIKE: a name starts with it */
        public string $start,
        /** LIKE: a word of a name starts with it */
        public string $wordStart,
        /** Postgres regex: a name holds it as a whole word */
        public string $wholeWord,
    ) {
    }
}
