<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One round's part in a registration by rounds: its own number of places (null = no limit besides the event's), whether it
 * is left out - the organiser fills it themselves - and whether one person registers the whole pair or team: the number
 * counts those then
 */
final readonly class RoundPlaces
{
    public function __construct(
        public string $roundId,
        public null|int $capacity,
        public bool $leftOut,
        // Null = as it is. A change comes with the number of places anew (WholeTeamRounds)
        public null|bool $wholeTeams = null,
    ) {
    }
}
