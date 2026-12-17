<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A host lets somebody be heard in a live video room (docs/features/online-competitions/venue.md §2.2 "Who may be
 * heard"); allowed already = nothing changes
 */
readonly final class AllowLiveVideoVoice
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $customParticipantId,
        public null|string $allowedByPlayerId,
    ) {
    }
}
