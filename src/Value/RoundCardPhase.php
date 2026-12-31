<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a round's card on the lock screen is about (docs/features/mobile-apps/lock-screen.md "A round")
 */
enum RoundCardPhase: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    // The organiser stopped the clock of a round in a hall: it goes on from there, or the round was over early
    case Paused = 'paused';
    // The limit has passed, or the results are out
    case Over = 'over';
}
