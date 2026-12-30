<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * The puzzle the same form saved before, still in the collection the new one went into: mostly the name with the typing
 * mistake. Nothing is overwritten, so the player is shown the way to it.
 */
readonly final class UnlistedPuzzleStillThere
{
    public function __construct(
        public string $unlistedPuzzleId,
        public string $name,
    ) {
    }
}
