<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Delete" of a solve typed by hand - never of one a file said (docs/features/data-import/unlisted-puzzles.md "A solve by hand").
 */
readonly final class DeleteUnlistedSolve
{
    public function __construct(
        public string $resultId,
        public string $unlistedPuzzleId,
        public string $playerId,
    ) {
    }
}
