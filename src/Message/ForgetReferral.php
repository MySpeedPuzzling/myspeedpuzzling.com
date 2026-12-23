<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The player removed the referral code they had entered or came with
 */
readonly final class ForgetReferral implements SerializedByLock
{
    public function __construct(
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'pending-referral-' . $this->playerId;
    }
}
