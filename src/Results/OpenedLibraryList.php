<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class OpenedLibraryList
{
    public function __construct(
        public PlayerProfile $owner,
        public null|PlayerProfile $viewer,
        // Nothing of it is shown to somebody who may not see it
        public bool $mayBeSeen,
    ) {
    }

    public function isOwn(): bool
    {
        return $this->viewer?->playerId === $this->owner->playerId;
    }
}
