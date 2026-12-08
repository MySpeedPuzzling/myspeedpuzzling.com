<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event's team hides a Community photo from the event (docs/features/galleries.md §4.2, §7): not moderation - the
 * photo stays the uploader's, who sees it marked; nobody else does. Under the event's photos lock.
 */
readonly final class HideEventPhoto implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $photoId,
        // The event's team (CompetitionEditVoter::COMPETITION_EDIT) or an admin - re-checked by the handler
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return HideResultFromEventPhotos::lockKeyOf($this->competitionId);
    }
}
