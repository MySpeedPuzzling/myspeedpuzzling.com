<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * Somebody may no longer be heard in a live video room - the pages stop playing their voice at once
 * (docs/features/online-competitions/venue.md §2.2); not on the list = nothing changes. A host's "Mute" in the lounge
 * (venue-parts.md §4): `hostPlayerId` + `competitionId` log it. Under the lounge's lock.
 */
readonly final class StopLiveVideoVoice implements SerializedByLock
{
    public function __construct(
        public string $scope,
        public string $customParticipantId,
        public null|string $competitionId = null,
        public null|string $hostPlayerId = null,
        public null|string $participantId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
