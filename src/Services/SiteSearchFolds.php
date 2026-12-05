<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\SearchText;

/**
 * SearchText::fold() remembered across requests for the site search (docs/features/site-search.md): every keystroke
 * matches the typed words against the folded text of every public event, series and organization, and folding
 * thousands of texts costs ~35 µs each (100 ms for 3,000) - the texts barely change between requests.
 *
 * Kept for the worker's life on purpose (no ResetInterface): fold() is a pure function of its input, and the inputs are
 * the public names and places of publicly visible events and organizations - nothing about a viewer, and which rows are
 * visible is decided by each request's own SQL, never by this memory. Capped at MAX_ENTRIES (then started over).
 */
final class SiteSearchFolds
{
    public const int MAX_ENTRIES = 20000;

    /** @var array<string, string> */
    private array $folds = [];

    public function fold(string $text): string
    {
        if (isset($this->folds[$text])) {
            return $this->folds[$text];
        }

        if (count($this->folds) >= self::MAX_ENTRIES) {
            $this->folds = [];
        }

        return $this->folds[$text] = SearchText::fold($text);
    }
}
