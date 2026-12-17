<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A host keeps somebody out of the event's live video (docs/features/online-competitions/venue.md §2.3): a participant
 * of the event, until a moment or for the whole event (null). Stored only - the controller dispatches
 * RemoveFromLiveVideo right after the commit, which takes them out of every room at RealtimeKit.
 */
readonly final class BanFromLiveVideo
{
    public function __construct(
        public string $banId,
        public string $competitionId,
        public string $participantId,
        public null|string $bannedByPlayerId,
        public null|\DateTimeImmutable $until,
    ) {
    }
}
