<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "What counts" on the rating card: the strongest puzzles of a player's MSP Rating and how many count in all
 */
readonly final class RatingWhatCounts
{
    /**
     * @param list<RatingWhatCountsEntry> $entries strongest first, secret puzzles left out
     */
    public function __construct(
        public array $entries,
        public int $firstAttemptsCounting,
        public int $bestTimesCounting,
        // One puzzle can count twice, with its first try and its best time
        public int $puzzlesCounting,
    ) {
    }

    public function totalCounting(): int
    {
        return $this->firstAttemptsCounting + $this->bestTimesCounting;
    }

    // Entries counting beyond the ones listed (secret puzzles among them)
    public function moreCounting(): int
    {
        return max(0, $this->totalCounting() - count($this->entries));
    }
}
