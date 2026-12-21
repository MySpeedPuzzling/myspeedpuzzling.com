<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LiveEventShortcutRole;
use SpeedPuzzling\Web\Value\LiveEventWhen;

/**
 * One event of the "Your event is live" pill (docs/features/live-event-shortcut.md): its name, where a tap leads and
 * the event day it is shown for (`day`, 'Y-m-d' in the event's zone), today's live windows and what they say now
 * (LiveEventWhen - the browser counts on from the same windows, live_event_pill_controller.js).
 */
readonly final class LiveEventShortcut
{
    /**
     * @param array<string, string> $routeParameters
     * @param list<array{0: int, 1: int}> $windows today's [start, end) in Unix seconds, by start
     * @param string $zone the zone "starts at 18:30" is said in before the browser says it in the device's
     */
    public function __construct(
        public string $competitionId,
        public string $name,
        public LiveEventShortcutRole $role,
        public string $route,
        public array $routeParameters,
        public string $day,
        public array $windows = [],
        public LiveEventWhen $when = new LiveEventWhen(LiveEventWhen::UNKNOWN, 'today'),
        public string $zone = 'UTC',
    ) {
    }
}
