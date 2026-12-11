<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LineUp;

/**
 * The pair/team time estimates of one page for one line-up (ResolveLineUpEstimates,
 * docs/features/pair-team-predictions/README.md) - for a signed-in viewer; templates get null for a guest.
 * - `locked`: the VIEWER has no membership - nothing queried;
 * - `optedOut`: the VIEWER switched time predictions off - nothing queried (D8: a partner's switch does not matter);
 * - else the estimates by puzzle id; a puzzle missing from them has none to show (secret, no pace, no fit yet).
 */
readonly final class LineUpEstimates
{
    /**
     * @param array<string, LineUpEstimate> $byPuzzle
     */
    private function __construct(
        public bool $locked,
        public bool $optedOut,
        public null|LineUp $lineUp,
        public array $byPuzzle,
    ) {
    }

    public static function locked(): self
    {
        return new self(locked: true, optedOut: false, lineUp: null, byPuzzle: []);
    }

    public static function optedOut(): self
    {
        return new self(locked: false, optedOut: true, lineUp: null, byPuzzle: []);
    }

    /**
     * @param array<string, LineUpEstimate> $byPuzzle
     */
    public static function shown(LineUp $lineUp, array $byPuzzle): self
    {
        return new self(locked: false, optedOut: false, lineUp: $lineUp, byPuzzle: $byPuzzle);
    }

    public function of(string $puzzleId): null|LineUpEstimate
    {
        return $this->byPuzzle[$puzzleId] ?? null;
    }

    public function showsTimes(): bool
    {
        return $this->locked === false && $this->optedOut === false;
    }

    public function hasAny(): bool
    {
        return $this->byPuzzle !== [];
    }
}
