<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a run of PruneLiveVideoPeople did
 */
readonly final class PrunedLiveVideoPeople
{
    public function __construct(
        // Rooms nobody of the event is left in
        public int $rooms,
        public int $participants,
        // Rooms that stay for the next run: RealtimeKit did not do it, or somebody is connected
        public int $failed = 0,
        public int $inUse = 0,
        // Rooms this run did not get to (RealtimeKit not answering, enough for one day)
        public int $left = 0,
    ) {
    }
}
