<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * RealtimeKit does not know the meeting of a live video room any more, or it is in another app (LiveVideoRooms): the room
 * goes with its stored participants (docs/features/online-competitions/venue.md §2.6) - made anew right after
 */
readonly final class ForgetLiveVideoRoom
{
    public function __construct(
        public string $roomId,
    ) {
    }
}
