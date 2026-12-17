<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The member shows the photos of a pair/team result they hid on their own profile again (docs/features/result-photos.md "Hide from my profile").
 */
readonly final class ShowResultPhotosOnMyProfileAgain implements SerializedByLock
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
}
