<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LiveEventShortcutRole;

/**
 * One event of the "Your event is live" pill (docs/features/live-event-shortcut.md): its name, where a tap leads and
 * the event day it is shown for (`day` - the dismissal remembers it, so a dismissed pill comes back on the next event day).
 */
readonly final class LiveEventShortcut
{
    /**
     * @param array<string, string> $routeParameters
     */
    public function __construct(
        public string $competitionId,
        public string $name,
        public LiveEventShortcutRole $role,
        public string $route,
        public array $routeParameters,
        public string $day,
    ) {
    }

    /**
     * The key a dismissal is stored under (live_event_pill_controller.js)
     */
    public function dismissKey(): string
    {
        return $this->competitionId . ':' . $this->day;
    }
}
