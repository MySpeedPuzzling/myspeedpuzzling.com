<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Estimates for" (docs/features/pair-team-predictions/README.md D4): the pair/team whose estimates the player's lists
 * show - null = Solo, else a team the player is in.
 */
readonly final class ChangeEstimatesLineUp
{
    public function __construct(
        public string $playerId,
        public null|string $teamId,
    ) {
    }
}
