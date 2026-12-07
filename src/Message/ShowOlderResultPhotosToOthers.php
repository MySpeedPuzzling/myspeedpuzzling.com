<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Show all N older photos to others" in Edit profile (docs/features/result-photos.md §1) - the one opt-in for the
 * photos a player uploaded before the "Show to others" switch existed: every result they added (tracker) with a photo
 * and no decision yet gets "Show to others" on. A result switched off by hand stays off; imported event results have
 * no photos. The handler answers how many results it switched on.
 */
readonly final class ShowOlderResultPhotosToOthers
{
    public function __construct(
        public string $playerId,
    ) {
    }
}
