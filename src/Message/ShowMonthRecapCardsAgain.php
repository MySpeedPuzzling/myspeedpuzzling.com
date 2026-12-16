<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Show the card again" in Statistics, for a player left in peace (docs/features/month-recap.md "The card")
 */
readonly final class ShowMonthRecapCardsAgain implements SerializedByLock
{
    public function __construct(
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'month-recap-card-' . $this->playerId;
    }
}
