<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Somebody who is not the owner put this puzzle on the list (docs/features/collections/types-and-look.md "Adding
 * together"). Of a masked person - private to the viewer, or a block stands between them - nothing is here but that.
 */
readonly final class WhoAddedPuzzle
{
    public function __construct(
        public bool $isViewer,
        // Their account is gone
        public bool $isFormer,
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
    ) {
    }

    public function isMasked(): bool
    {
        return $this->playerId === null && $this->isFormer === false;
    }

    /**
     * The name "Added by …" says: none for the viewer ("Added by you"), somebody who is gone or somebody hidden
     */
    public function nameOnRow(): null|string
    {
        return $this->isViewer ? null : $this->displayName();
    }

    public function displayName(): null|string
    {
        return $this->playerCode === null ? null : PlayerDisplayName::of($this->playerName, $this->playerCode);
    }
}
