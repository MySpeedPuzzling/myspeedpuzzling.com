<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\SecretPuzzleWaitsFor;

/**
 * One secret puzzle of a round as its hosts read it on a page others may see too - the control room, the Round Stopwatch
 * page (RoundSecretPuzzles): exactly what a puzzler sees of it now, and what lets out the rest. Never the catalogue puzzle's
 * id, never the name or picture that is still hidden, so no page can print it by mistake.
 */
readonly final class RoundSecretPuzzle
{
    public function __construct(
        // competition_round_puzzle.id - what "Reveal now" posts to
        public string $roundPuzzleId,
        // "Secret puzzle 2": its place among the round's secret puzzles, in the round's order - revealed ones keep theirs.
        // Null = the round's only one
        public null|int $number,
        // Null while hidden from everybody
        public null|string $name,
        public null|string $image,
        // Null where puzzlers do not see it either
        public null|int $pieces,
        // Null = nothing of it is hidden any more
        public null|SecretPuzzleWaitsFor $waitsFor,
        // The moment of SecretPuzzleWaitsFor::Moment
        public null|DateTimeImmutable $until,
        // When this round let it out, null = not yet
        public null|DateTimeImmutable $revealedAt,
        // "Reveal now" would let something of it out in this round
        public bool $canBeRevealed,
        // ... but its name / its picture stay hidden then: another round keeps them, or an unboxed picture its results
        public bool $nameStaysHidden,
        public bool $pictureStaysHidden,
        // Hidden by the puzzle's own hide, not by another round (a placeholder hidden by hand)
        public bool $isKeptBySite,
    ) {
    }

    public function isPictureOnly(): bool
    {
        return $this->name !== null;
    }
}
