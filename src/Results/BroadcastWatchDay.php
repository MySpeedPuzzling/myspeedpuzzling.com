<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\YoutubeVideoId;

/**
 * An event day whose broadcast the viewer may watch (BroadcastWatchGate): the event, the day and the organiser's YouTube
 * stream - "Watch the broadcast" exists only while the Broadcast is on and has a stream (`video` not null).
 */
readonly final class BroadcastWatchDay
{
    public function __construct(
        public Competition $competition,
        public LoungeDay $day,
        // The event is public - false only for its editors looking at a draft, a pending or a rejected event
        public bool $isPublic,
        // The Broadcast's stream: null = the Broadcast is off or has no YouTube link - no page at all
        public null|YoutubeVideoId $video,
        // False = the stream's owner turned off "Allow embedding" (YouTube's oEmbed when the link was saved): the page
        // links out to YouTube instead of a player that would only say "Video unavailable"
        public bool $embeddable = true,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->video !== null;
    }
}
