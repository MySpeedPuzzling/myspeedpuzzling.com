<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A member of the organization's team makes another team member the holder of one of the organization's collections
 * (organization-collections.md O16).
 */
readonly final class HandOverOrganizationCollection
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public string $newHolderId,
    ) {
    }
}
