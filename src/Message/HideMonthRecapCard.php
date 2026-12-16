<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * × on the month recap's card (docs/features/month-recap.md "The card"): this month's card stays away, on every device
 */
readonly final class HideMonthRecapCard implements SerializedByLock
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
