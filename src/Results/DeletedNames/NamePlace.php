<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\DeletedNames;

use SpeedPuzzling\Web\Value\ParticipantNames\NamePlaceKind;

/**
 * One place a person's name was found in (GetPlacesOfName).
 */
readonly final class NamePlace
{
    public function __construct(
        public NamePlaceKind $kind,
        public string $id,
        // As it is written there
        public string $name,
        // The event, the ranking, or whose result - what the admin knows the place by
        public string $where,
        // Certainly theirs: the person the admin chose and what is tied to them. It cannot be unticked
        public bool $isTheirs = false,
        public null|string $competitionId = null,
        public null|string $leagueId = null,
        // Of a pair or team with other people's results
        public null|int $count = null,
        // A participant's row only: hidden from the public already, and removed from the event
        public bool $isHidden = false,
        public bool $isRemoved = false,
    ) {
    }

    /**
     * What the page sends back for a ticked place
     */
    public function reference(): string
    {
        return $this->kind->value . ':' . $this->id;
    }
}
