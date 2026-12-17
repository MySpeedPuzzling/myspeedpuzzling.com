<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * One round as its organiser's lists sort it: a night of a league (LeagueNight) or a round of an event (EventRound).
 * LeagueNightsNow picks from a list of them the one that gets the page's solid button.
 */
interface RoundToWorkOn
{
    // null = nothing to enter there (another organiser's round, a past one nobody is in)
    public null|LeagueNightState $state { get; }

    // Its local day, in its own time zone, is today / still to come
    public bool $today { get; }

    public bool $toCome { get; }
}
