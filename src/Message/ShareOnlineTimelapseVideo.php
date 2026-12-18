<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The owner's "Others can watch it" for a time-lapse video (venue.md §5, §7) - from the compete page (the personal link)
 * or the video's page (signed in, the proven owner). The caller has checked the owner; the handler checks the video
 * belongs to `participantId`. Answers whether others may watch it now.
 */
readonly final class ShareOnlineTimelapseVideo
{
    public function __construct(
        public string $videoId,
        public string $participantId,
        public bool $shared,
    ) {
    }
}
