<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The player became a member (web checkout, gift purchase, store subscription): whoever the account remembers as the
 * one who sent them becomes their Referral
 */
readonly final class AttributeReferral implements SerializedByLock
{
    public function __construct(
        public string $subscriberPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'pending-referral-' . $this->subscriberPlayerId;
    }
}
