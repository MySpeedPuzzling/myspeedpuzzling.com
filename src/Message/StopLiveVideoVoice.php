<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Somebody may no longer be heard in a live video room - the pages stop playing their voice at once
 * (docs/features/online-competitions/venue.md §2.2); not on the list = nothing changes
 */
readonly final class StopLiveVideoVoice
{
    public function __construct(
        public string $scope,
        public string $customParticipantId,
    ) {
    }
}
