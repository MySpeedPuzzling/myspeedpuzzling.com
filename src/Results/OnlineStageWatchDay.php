<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * An event day whose Stage the viewer may watch (OnlineStageWatchGate): the event, the day, and what the page may show
 * of it - the event's "Allow spectators" switch and whether there is live video to watch on that day.
 */
readonly final class OnlineStageWatchDay
{
    public function __construct(
        public Competition $competition,
        public LoungeDay $day,
        // The event is public - false only for its editors looking at a draft, a pending or a rejected event
        public bool $isPublic,
        // "Allow spectators" (online_stage_settings) - off: no public page at all
        public bool $spectatorsAllowed,
        // A media server is configured and a round of the day streams (design §4.5: A4 reads "has a hall" here)
        public bool $videoAvailable,
    ) {
    }

    /**
     * The page may be shown and its key handed out: the switch on and video to watch
     */
    public function isOpen(): bool
    {
        return $this->spectatorsAllowed && $this->videoAvailable;
    }
}
