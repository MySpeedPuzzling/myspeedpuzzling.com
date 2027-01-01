<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

readonly final class ConnectedCompetitionParticipant
{
    public function __construct(
        public string $participantId,
        public string $participantName,
        /** Null for a private player the viewer may not see - nothing of their profile (GetCompetitionParticipants) */
        public null|string $playerId,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|int $fastestTime,
        public null|int $averageTime,
        public int $solvedPuzzleCount,
        /** @var array<string> */
        public array $rounds = [],
        public bool $isPrivate = false,
        /** A tap on the name opens the player card - not for a hidden player, nor for a name merely picked at an online event */
        public bool $opensPlayerCard = false,
        /** The organisers hid the name (hidden-names.md): "Hidden Puzzler", no profile, no numbers */
        public bool $isNameHidden = false,
    ) {
    }
}
