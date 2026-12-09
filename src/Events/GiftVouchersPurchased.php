<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;

/**
 * A gift voucher purchase was paid and its vouchers exist - the buyer gets them by e-mail
 */
readonly final class GiftVouchersPurchased
{
    public function __construct(
        public UuidInterface $voucherPurchaseId,
    ) {
    }
}
