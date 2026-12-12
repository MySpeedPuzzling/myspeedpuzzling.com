<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The round of a waiting hidden result starts later now: the row's `release_at` follows it and a new delayed release is
 * queued for it - only while $expectedReleaseAt is still the row's (nothing changed it meanwhile).
 */
readonly final class FollowRoundOfHiddenResult implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        public DateTimeImmutable $expectedReleaseAt,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
