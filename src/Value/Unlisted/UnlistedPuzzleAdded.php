<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * What AddUnlistedPuzzle answers: the player's unlisted puzzle - the new one, or the one they had already (the same name,
 * pieces and brand are one unlisted puzzle, wherever it came from).
 */
readonly final class UnlistedPuzzleAdded
{
    public function __construct(
        public string $unlistedPuzzleId,
        public bool $alreadyThere,
    ) {
    }
}
