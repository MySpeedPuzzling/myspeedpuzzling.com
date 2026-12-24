<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The player's tries of the puzzle as bars (docs/features/result-page.md), built by RecapTriesBuilder
 */
readonly final class RecapTries
{
    /**
     * @param list<RecapTry> $tries newest first
     */
    public function __construct(
        public array $tries,
        // Of the result the page is about; null = not faster, or nothing to compare with
        public null|int $fasterThanLast,
        public null|int $fasterThanFirst,
    ) {
    }

    public function hasMore(): bool
    {
        return $this->waiting() > 0;
    }

    /** How many stand behind "Show 7 more" */
    public function waiting(): int
    {
        return count(array_filter($this->tries, static fn (RecapTry $try): bool => !$try->shownFirst));
    }

    public function savesTime(): bool
    {
        return array_any($this->tries, static fn (RecapTry $try): bool => $try->savedShare > 0);
    }
}
