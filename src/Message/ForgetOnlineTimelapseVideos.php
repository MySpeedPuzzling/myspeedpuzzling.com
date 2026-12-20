<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Every time-lapse video row of a participant's online entries (venue.md §5) - their media consent withdrawn, their
 * "Make my time-lapse" switched off, or their account deleted (DeleteOnlineMediaOfParticipantHandler, first): a render
 * still running then finds its row gone and deletes what it made (RecordOnlineTimelapseRendered). The MP4 objects and
 * their media rows go with the rest of the time-lapse. Not routed: handled at once, in its own transaction.
 */
readonly final class ForgetOnlineTimelapseVideos
{
    public function __construct(
        public string $participantId,
        // The video of a solve recorded in advance stays (venue-parts.md §7): only the "Make my time-lapse" switch went off
        public bool $keepAdvance = false,
    ) {
    }
}
