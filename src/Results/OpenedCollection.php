<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\Organization;

/**
 * A collection somebody asked for, as they stand to it - made by Services\OpenCollection, the one gate of its page and of the
 * answers that page fetches.
 */
readonly final class OpenedCollection
{
    public function __construct(
        public CollectionOverview $collection,
        // Whose it is - on an organization's collection its holder, whom nobody is told of (organization-collections.md O13)
        public PlayerProfile $owner,
        public null|PlayerProfile $viewer,
        public null|Organization $organization,
        // Nothing of it is shown to somebody who may not see it (CollectionAccess::canView())
        public bool $mayBeSeen,
    ) {
    }

    /**
     * The holder's own tools: never on an organization's collection, there the holder is one of its team (O3)
     */
    public function isOwn(): bool
    {
        return $this->organization === null && $this->viewer?->playerId === $this->owner->playerId;
    }
}
