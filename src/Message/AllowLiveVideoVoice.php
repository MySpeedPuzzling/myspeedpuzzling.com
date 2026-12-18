<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host lets somebody be heard in a live video room (docs/features/online-competitions/venue.md §2.2 "Who may be
 * heard") - in a lounge "Let speak" (venue-parts.md §4): `participantId` whose voice it is (their raised hand is
 * lowered, the action logged), `presenceRoundId` / `presenceKey` where their page's heartbeat is recorded (a page gone
 * frees the place - LiveVideoVoices). Allowed already = nothing changes. Under the lounge's lock (the 12 places).
 */
readonly final class AllowLiveVideoVoice implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $customParticipantId,
        public null|string $allowedByPlayerId,
        public null|string $participantId = null,
        public null|string $presenceRoundId = null,
        public null|string $presenceKey = null,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
