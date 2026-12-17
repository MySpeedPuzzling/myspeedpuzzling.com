<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A member of a pair/team hides the photos of a result another player added from their own profile (docs/features/result-photos.md "Hide from my profile"). The result, its photos and the tracker's "Show to others" switch stay as they are.
 */
readonly final class HideResultPhotosFromMyProfile implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $resultId,
    ) {
    }

    /**
     * Two taps at once never reach the unique index as an error: the second finds the first's row
     */
    public function lockKey(): string
    {
        return HideResultPhotosFromMyProfile::lockKeyOf($this->playerId);
    }

    public static function lockKeyOf(string $playerId): string
    {
        return 'profile-hidden-photos-' . strtolower($playerId);
    }
}
