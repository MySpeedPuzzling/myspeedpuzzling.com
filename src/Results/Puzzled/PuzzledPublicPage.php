<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * A player's opt-in Puzzled public page as one row (GetPuzzledPublicPage) - what PuzzledFeature::isPublicPageOpenTo()
 * decides from: whether the owner opened it (turned on, and public or confirmed the warning as a private player) and
 * whether a block stands between the owner and this request's viewer, in either direction.
 */
readonly final class PuzzledPublicPage
{
    public function __construct(
        public string $ownerId,
        public bool $isOpen,
        public bool $blockedWithViewer,
    ) {
    }
}
