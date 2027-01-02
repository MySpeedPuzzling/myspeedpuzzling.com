<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Estimates for" (docs/features/pair-team-predictions/README.md D4): whose estimates the player's lists show - a team the
 * player is in, or the people ticked in "Choose people…" (their codes; the same people as one of the player's teams are that
 * team). Neither = Solo.
 */
readonly final class ChangeEstimatesLineUp
{
    /**
     * @param list<string> $codes "#CODE" or "CODE"
     */
    public function __construct(
        public string $playerId,
        public null|string $teamId,
        public array $codes = [],
    ) {
    }
}
