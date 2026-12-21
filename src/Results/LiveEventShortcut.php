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
     * @param array<int, string> $startZones each window's start => the zone of its round: "starts at 18:30" is said there
     * @param null|int $goneAt when the browser takes it away (Unix seconds): the event day's midnight, later when a
     *                         round is still live then; null = the next page decides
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
        public array $startZones = [],
        public null|int $goneAt = null,
    ) {
    }

    public function zoneOf(int $start): string
    {
        return $this->startZones[$start] ?? 'UTC';
    }
}
