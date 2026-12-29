<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class RoundSecretPuzzlesNow
{
    /**
     * @param list<RoundSecretPuzzle> $puzzles in the round's order, revealed ones too
     * @param null|int $nextRevealAtMs RoundPuzzlesNow::$nextRevealAtMs - a page reads the list again then
     */
    public function __construct(
        public array $puzzles,
        public null|int $nextRevealAtMs,
    ) {
    }
}
