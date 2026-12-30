<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/** Somebody with an account named as a teammate for a round that is still ahead (GetNamedTeammates) */
readonly final class NamedTeammate
{
    public function __construct(
        public string $playerId,
        // Whose registration names them
        public string $askerParticipantId,
        // As the event's public pages show it
        public string $askerName,
        public string $askerPlayerId,
        public string $roundId,
        public string $roundName,
        public null|GeneratedRoundName $generatedRoundName,
        public DateTimeImmutable $answeredAt,
        public bool $wasTold,
    ) {
    }
}
