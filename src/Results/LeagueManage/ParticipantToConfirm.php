<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * A participant whose player picked the name themselves, for the organiser to confirm (GetParticipantsToConfirm).
 */
readonly final class ParticipantToConfirm
{
    public function __construct(
        public string $participantId,
        // As the event's list has it
        public string $name,
        public string $competitionId,
        public string $competitionName,
        public string $playerId,
        // Null = a profile the viewer may not see, as in the participants sheet
        public null|string $playerName,
        public null|string $playerCode,
        // False = linked before it was recorded how
        public bool $picked,
        // Another player asked for this name too - a request waits in the participants sheet
        public bool $disputed,
        // Names this very link in a form: another player linked by then has another key, and the player's id is in no page
        public string $key,
    ) {
    }

    public function account(): null|string
    {
        return PlayerDisplayName::orNull($this->playerName, $this->playerCode);
    }

    public function formValue(): string
    {
        return $this->participantId . ':' . $this->key;
    }

    /**
     * The organiser can tell who it is from the list alone - the others are confirmed one by one, never with "all".
     */
    public function isClear(): bool
    {
        return $this->playerCode !== null && $this->disputed === false;
    }
}
