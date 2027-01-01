<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who does something in their pair or team of a round: with an account, or by the personal link of a registration without one -
 * exactly one of them
 */
final readonly class WholeTeamActor
{
    public string $competitionId;
    public string $roundId;

    public function __construct(
        string $competitionId,
        string $roundId,
        public null|string $playerId,
        public null|string $guestRegistrationId = null,
    ) {
        $this->competitionId = strtolower($competitionId);
        $this->roundId = strtolower($roundId);
    }
}
