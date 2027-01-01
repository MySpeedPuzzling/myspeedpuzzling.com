<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;

/**
 * A solve typed by hand on the player's own unlisted puzzle (docs/features/data-import/unlisted-puzzles.md "A solve by hand").
 */
readonly final class AddUnlistedSolve
{
    public function __construct(
        // One per opened form: sent twice it is one solve
        public UuidInterface $resultId,
        public string $unlistedPuzzleId,
        public string $playerId,
        public UnlistedSolve $solve,
    ) {
    }
}
