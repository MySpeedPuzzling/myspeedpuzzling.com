<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The word list as SearchWords keeps it, with its age.
 */
readonly final class SearchWordsSnapshot
{
    public function __construct(
        public SearchWordList $words,
        public DateTimeImmutable $builtAt,
    ) {
    }
}
