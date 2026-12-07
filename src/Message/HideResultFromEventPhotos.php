<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event's team hides a shared finish from its Community photos (docs/features/galleries.md §4.2). The result, its
 * photos and its "Show to others" switch stay as they are - it is gone from this event's Photos page only.
 */
readonly final class HideResultFromEventPhotos implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        // Who hides it - the event's team (CompetitionEditVoter::COMPETITION_EDIT) or an admin
        public string $playerId,
        public string $resultId,
    ) {
    }

    /**
     * Two taps at once never reach the unique index as an error: the second finds the first's hide
     */
    public function lockKey(): string
    {
        return self::lockKeyOf($this->competitionId);
    }

    public static function lockKeyOf(string $competitionId): string
    {
        return 'event-photos-' . strtolower($competitionId);
    }
}
