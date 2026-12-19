<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One person a giveaway of the event may draw from (GetOnlineGiveawayPool) - the organiser's name, for the hosts only
 */
readonly final class OnlineGiveawayPoolPerson
{
    public function __construct(
        public string $participantId,
        public null|string $playerId,
        public string $name,
        public bool $came,
        public bool $finished,
        public bool $unofficial = false,
    ) {
    }
}
