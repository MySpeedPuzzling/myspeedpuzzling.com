<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The switches of the apps' lock screen cards (docs/features/mobile-apps/lock-screen.md "The switches"), kept in
 * PushSettings::$lockScreen. All of them are on until the player says otherwise.
 */
enum LockScreenSwitch: string
{
    case Stopwatch = 'stopwatch';
    case Competitions = 'competitions';
    case BestTime = 'best_time';

    public function enabledByDefault(): bool
    {
        return true;
    }

    /**
     * There is no card of a competition yet: its switch is stored like the others, the settings show it once there is one
     */
    public function isOffered(): bool
    {
        return $this !== self::Competitions;
    }
}
