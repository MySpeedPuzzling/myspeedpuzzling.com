<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventsPage;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\UsState;

/**
 * A US state's chip on the events page (docs/features/us-states.md): its public, in-person upcoming dates (live +
 * upcoming). The key is the events page scope key (`us-wi`).
 */
readonly final class StateCount
{
    public function __construct(
        public UsState $state,
        public int $upcoming,
    ) {
    }

    public function key(): string
    {
        return CountryCode::us->name . '-' . $this->state->urlCode();
    }
}
