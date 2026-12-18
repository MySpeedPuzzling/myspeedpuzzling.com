<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A live video room here and its meeting at RealtimeKit (GetLiveVideoMeetings)
 */
readonly final class LiveVideoMeeting
{
    public function __construct(
        public string $roomId,
        public string $meetingId,
    ) {
    }
}
