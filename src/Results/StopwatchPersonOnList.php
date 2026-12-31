<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody a stopwatch is for, as its owner sees them. A private player the owner may not see is their code and nothing else
 */
readonly final class StopwatchPersonOnList
{
    public function __construct(
        public string $personId,
        // What the add form takes: "#CODE" for a player, the name for a guest
        public string $value,
        public string $label,
        // null for a guest and for a hidden player
        public null|string $playerId,
        public null|string $countryCode,
        public null|string $avatar,
        public bool $isGuest,
        public bool $isHidden,
    ) {
    }
}
