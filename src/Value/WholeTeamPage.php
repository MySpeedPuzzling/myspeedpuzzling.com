<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** Whose own pair or team it is and where it stands: "Your registration" of an account, or the page of a personal link */
readonly final class WholeTeamPage
{
    public function __construct(
        public string $competitionId,
        public null|string $playerId,
        public null|string $guestRegistrationId,
        // The row of the personal link
        public null|string $participantId,
        // Of the windows (WholeTeamStep), with these parameters and the round's
        public string $route,
        /** @var array<string, string> */
        public array $parameters,
        // The page the card stands on
        public string $url,
        public string $csrfId,
    ) {
    }

    public function actor(string $roundId): WholeTeamActor
    {
        return new WholeTeamActor($this->competitionId, $roundId, $this->playerId, $this->guestRegistrationId);
    }
}
