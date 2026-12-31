<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody offered in the window "Who is solving with you?"
 */
readonly final class PersonToChoose
{
    public function __construct(
        // What is sent, as in the add form: "#CODE" for a player, the name for a guest
        public string $value,
        public string $label,
        // null for a guest and for a hidden player
        public null|string $playerId,
        public null|string $countryCode,
        public null|string $avatar,
        public bool $isGuest,
        public bool $isHidden,
        public int $resultsTogether = 0,
    ) {
    }
}
