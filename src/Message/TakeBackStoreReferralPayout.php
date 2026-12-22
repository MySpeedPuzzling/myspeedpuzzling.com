<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The store returned this payment to the player: the affiliate's share of it goes too
 */
readonly final class TakeBackStoreReferralPayout implements SerializedByLock
{
    public function __construct(
        public string $paymentExternalId,
    ) {
    }

    public function lockKey(): string
    {
        return 'affiliate-payout-' . $this->paymentExternalId;
    }
}
