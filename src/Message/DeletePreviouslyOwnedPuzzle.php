<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The owner deletes one of their "Previously owned" entries - its photos go with it
 * (docs/features/collections/home-collection/README.md "Selling and swapping").
 */
readonly final class DeletePreviouslyOwnedPuzzle
{
    public function __construct(
        public string $playerId,
        public string $previouslyOwnedPuzzleId,
    ) {
    }
}
