<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The finish that stands (OnlineFinishRule): one or more taps of different devices within the undo window. Its moment
 * is the earliest of them (`eventId` / `deviceId` = that tap) - or the confirmed moment when a result was confirmed
 * from one of its taps; `lastMomentMs` is its latest tap, whose undo window closes last.
 */
final readonly class OnlineFinish
{
    /**
     * @param list<string> $tapIds every tap of the finish, by moment
     */
    public function __construct(
        public string $eventId,
        public string $deviceId,
        public int $momentMs,
        public int $lastMomentMs,
        public array $tapIds,
        // A tap of it was followed by "Keep puzzling" (only when the rule keeps such a finish - the review's suggestion)
        public bool $continued = false,
    ) {
    }

    /**
     * @return array{eventId: string, momentMs: int, deviceId: string, lastMomentMs: int}
     */
    public function toArray(): array
    {
        return [
            'eventId' => $this->eventId,
            'momentMs' => $this->momentMs,
            'deviceId' => $this->deviceId,
            'lastMomentMs' => $this->lastMomentMs,
        ];
    }
}
