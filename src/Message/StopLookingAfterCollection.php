<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A librarian of an organization's collection stops looking after it themselves (organization-collections.md O23).
 */
readonly final class StopLookingAfterCollection
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
    ) {
    }
}
