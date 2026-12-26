<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * The organiser's YouTube stream on the Broadcast's director page (venue-parts.md §3 "As built: B", design §6.4): the
 * video's id (YoutubeVideoId, read by the caller from the pasted link), or null = no stream. While the Broadcast is on and
 * an id is set, "Watch the broadcast" exists. Never a stream key. Refused while the Broadcast is off. `embeddable` =
 * what YouTube's oEmbed said of the video, asked by the caller before dispatching (YoutubeOembed - a slow external call
 * never inside this message's lock or transaction): false = embedding turned off, null = no verdict.
 */
readonly final class ChangeBroadcastYoutubeLink implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public null|string $videoId,
        public null|bool $embeddable = null,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
