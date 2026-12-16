<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The player shared or saved their month: its card has done its work (docs/features/month-recap.md "The card")
 */
readonly final class MarkMonthRecapShared implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public DateTimeImmutable $month,
    ) {
    }

    public function lockKey(): string
    {
        return 'month-recap-card-' . $this->playerId;
    }
}
