<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\OnlineJoinCloses;

/**
 * Whether the event's join link offers a round and until when (docs/features/online-competitions/join-link.md §3.4,
 * D6) - a sibling of UpdateOnlineRoundSettings, so the settings form's callers stay as they are. Only for a round of the
 * competition the caller authorised that uses online timing.
 */
readonly final class ChangeOnlineRoundJoining
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public bool $joinOpen,
        public OnlineJoinCloses $joinCloses,
    ) {
    }
}
