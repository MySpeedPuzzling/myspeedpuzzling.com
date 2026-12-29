<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The round that keeps a puzzle secret the longest (GetPuzzlesKeptByRelatedRounds). For its organisers only: who may not
 * edit $competitionId reads neither the puzzle nor the round (SecretPuzzleKeptMessage).
 */
readonly final class PuzzleKeptByRound
{
    public function __construct(
        public string $puzzleId,
        public string $roundId,
        public string $roundName,
        public string $competitionId,
        public string $competitionName,
        public string $puzzleName,
        // Null = no moment: the organiser reveals it, or it waits for the round's results
        public null|DateTimeImmutable $until,
        // Unboxed: its picture stays back until the round's results are first published, revealed or not
        public bool $waitsForResults,
        public string $timezone,
        public bool $timezoneAssumed,
    ) {
    }

    /**
     * For the internal API and the log - a page says it in the organiser's words (SecretPuzzleKeptMessage).
     */
    public function sentence(): string
    {
        return sprintf(
            'Puzzle %s is still kept secret by the round "%s" (%s) of "%s" %s Nothing was changed.',
            $this->puzzleId,
            $this->roundName,
            $this->roundId,
            $this->competitionName,
            match (true) {
                $this->waitsForResults => 'until its results are published. Publish them first.',
                $this->until === null => 'until it is revealed there. Reveal it there first.',
                default => sprintf('until %s UTC. Reveal it there first, or wait until then.', $this->until->format('Y-m-d H:i')),
            },
        );
    }
}
