<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * A receiver of "Someone was faster than you" for one finish (GetOvertakenPlayers): their solo timed best on the puzzle
 * among the times logged before the finish, and whether they follow the finisher.
 */
readonly final class OvertakenPlayer
{
    public function __construct(
        public string $playerId,
        public int $bestSeconds,
        public bool $followsFinisher,
    ) {
    }
}
