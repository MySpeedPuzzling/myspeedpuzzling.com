<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/** Somebody in the reader's pair or team that one person registered (OwnWholeTeam) */
readonly final class OwnTeammate
{
    public function __construct(
        // Null while the team waits: nobody of it is a person of the event yet
        public null|string $participantId,
        // For whoever is in it: the real name, whatever the event's public pages show
        public string $name,
        public bool $isReader = false,
        public bool $isCaptain = false,
        // They have an account here, or registered themselves: the place is theirs alone to give up
        public bool $tookTheirPlace = false,
        // The captain wrote them down and nobody took the place: their link, their name and the place are the captain's to look after
        public bool $isWrittenDown = false,
        // Picked from the suggestions: asked in their bell, as far as the captain is told
        public bool $isPicked = false,
        // The organisers corrected the name: it is theirs now
        public bool $isNameCorrected = false,
        public bool $mayLookAfterTheTeam = false,
        // While the team waits: whom the captain picked, for the form that changes it
        public null|string $pickedPlayerId = null,
    ) {
    }

    /** `whole_team.state.*`, null = nothing to say */
    public function state(): null|string
    {
        return match (true) {
            $this->isCaptain => 'captain',
            $this->participantId === null => null,
            $this->tookTheirPlace => 'taken',
            $this->isWrittenDown && $this->isPicked => 'asked',
            $this->isWrittenDown => 'not_used',
            default => null,
        };
    }
}
