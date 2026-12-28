<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One member of a deleted pair or team (PuzzlingTeamAsItWas): a player, or a guest by name.
 */
readonly final class PuzzlingTeamMemberAsItWas
{
    public function __construct(
        public string $memberKey,
        public null|string $playerId,
        public null|string $guestName,
        public int $position,
    ) {
    }
}
