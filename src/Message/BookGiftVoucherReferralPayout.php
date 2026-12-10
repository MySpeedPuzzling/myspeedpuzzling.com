<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The gift success page attributes a referral (link cookie or typed code) after the webhook may already have recorded
 * the purchase - this books the referral share then. Serialized with RecordGiftVoucherPurchase on the checkout session.
 */
readonly final class BookGiftVoucherReferralPayout implements SerializedByLock
{
    public function __construct(
        public string $checkoutSessionId,
    ) {
    }

    public function lockKey(): string
    {
        return RecordGiftVoucherPurchase::lockKeyOf($this->checkoutSessionId);
    }
}
