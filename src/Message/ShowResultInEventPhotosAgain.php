<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event's team takes its hide of a shared finish back (docs/features/galleries.md §4.2): the finish is in the
 * event's Community photos again, for whoever it is shown to.
 */
readonly final class ShowResultInEventPhotosAgain implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        // Who shows it again - the event's team (CompetitionEditVoter::COMPETITION_EDIT) or an admin
        public string $playerId,
        public string $resultId,
    ) {
    }

    public function lockKey(): string
    {
        return HideResultFromEventPhotos::lockKeyOf($this->competitionId);
    }
}
