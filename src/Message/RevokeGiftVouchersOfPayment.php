<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A gift voucher payment came back - refunded in the Stripe Dashboard (`charge.refunded`) or a lost dispute. A full
 * refund or a lost dispute revokes the purchase's unused vouchers; a partial refund only warns (Jan decides).
 */
readonly final class RevokeGiftVouchersOfPayment
{
    public function __construct(
        public string $paymentIntentId,
        public bool $wholePayment,
        public string $reason,
    ) {
    }
}
