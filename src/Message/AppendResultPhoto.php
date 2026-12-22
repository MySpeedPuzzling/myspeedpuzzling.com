<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Puts one stored photo behind the photos a result has (the first one is its cover) - never touches the others, unlike
 * ArrangeResultPhotos, which takes off whatever it is not given. Under the same lock as that one, so two photos added at
 * the same moment both stay. (An edit form opened before and saved after still takes the photo off: it was not in it.) The handler answers false when the result has ResultPhoto::MAX_PHOTOS already.
 */
readonly final class AppendResultPhoto implements SerializedByLock
{
    /**
     * @param null|array<mixed> $metadata
     */
    public function __construct(
        public string $solvingTimeId,
        public string $playerId,
        public string $path,
        public null|array $metadata,
        public bool $achievementsLater = false,
        public bool $onlyWithoutPhoto = false,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-photos-' . strtolower($this->solvingTimeId);
    }
}
