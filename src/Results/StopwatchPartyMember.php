<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StopwatchPartyPace;

/**
 * Somebody in a stopwatch that several phones follow, as one of the others sees them
 */
readonly final class StopwatchPartyMember
{
    public function __construct(
        // Their row on the list, or SharedStopwatchState::OWNER: "who tapped" comes with it. It says nothing about who somebody nameless is
        public string $key,
        // null = "another puzzler": private or blocked for the viewer. Nothing else of this row says who it is
        public null|string $name,
        public null|string $playerId,
        public null|string $countryCode,
        public null|string $avatar,
        // A name without an account
        public bool $isGuest,
        // The face of somebody hidden
        public bool $isHidden,
        public bool $isOwner,
        public bool $isViewer,
        // Follows it on their own phone
        public bool $hasJoined,
        public StopwatchPartyPace $pace,
        // What their clock stood at, only when they are done. Never the time of a result
        public null|int $milliseconds,
        // Only for the owner, and only of somebody whom no other phone stops
        public null|string $personId,
    ) {
    }
}
