<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * RealtimeKit made the meeting of a live video room (LiveVideoRooms, outside any transaction) - it is stored as the
 * room of its scope (docs/features/online-competitions/venue.md §2.3)
 */
readonly final class RecordLiveVideoRoom
{
    public function __construct(
        public string $roomId,
        public string $competitionId,
        public string $scope,
        public string $kind,
        public string $providerAppId,
        public string $providerMeetingId,
    ) {
    }
}
