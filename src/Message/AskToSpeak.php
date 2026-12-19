<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * "Microphone" or "Raise hand" in the lounge (docs/features/online-competitions/venue-parts.md §4 "Who may be heard"):
 * the person of the personal link asks to be heard in the lounge of `scope` (the hall of the link's round's day).
 * `roundId` = the link's round (still solving there is refused), `identity` = their id in the day's video rooms (null
 * before their first key: nobody could hear them - refused `not_in_room`), `presenceKey` whose heartbeat counts for them.
 * `handOnly` = "Raise hand": in line whatever the places. The handler answers a LoungeVoiceAnswer; under the lounge's
 * lock, so 20 people at once open at most 12 microphones.
 */
readonly final class AskToSpeak implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public null|string $identity,
        public string $presenceKey,
        public bool $handOnly = false,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
