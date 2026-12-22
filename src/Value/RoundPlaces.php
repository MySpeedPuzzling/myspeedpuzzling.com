<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One round's part in a registration by rounds: its own number of places (null = no limit besides the event's) and
 * whether it is left out - the organiser fills it themselves
 */
final readonly class RoundPlaces
{
    public function __construct(
        public string $roundId,
        public null|int $capacity,
        public bool $leftOut,
    ) {
    }
}
