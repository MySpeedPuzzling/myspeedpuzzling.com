<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Another puzzle a waiting duplicate report says is the same one (GetPendingPuzzleProposals::locks()).
 */
readonly final class ReportedSamePuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
    ) {
    }
}
