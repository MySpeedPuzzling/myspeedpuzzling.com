<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A member of the organization's team gives the collection back to its holder (organization-collections.md): an
 * ordinary collection of the holder's own puzzles again.
 */
readonly final class DetachCollectionFromOrganization
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
    ) {
    }
}
