<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/** Somebody with an account who was written down for a pair or team and has not heard of it yet (GetAskedTeammates) */
readonly final class AskedTeammate
{
    public function __construct(
        public string $playerId,
        public string $captainParticipantId,
        public string $captainPlayerId,
        public string $roundId,
    ) {
    }
}
