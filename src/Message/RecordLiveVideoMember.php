<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * RealtimeKit made somebody's participant in a live video room (RealtimeKitKeys, outside any transaction) - stored so
 * their other devices get keys of the same participant and a ban finds it (docs/features/online-competitions/venue.md
 * §2.3)
 */
readonly final class RecordLiveVideoMember
{
    public function __construct(
        public string $memberId,
        public string $roomId,
        public string $customParticipantId,
        public string $providerParticipantId,
        public string $role,
        // The participant of the event the number is for, with the event day it is for (`Y-m-d`) - null for a host
        public null|string $participantId = null,
        public null|string $day = null,
    ) {
    }
}
