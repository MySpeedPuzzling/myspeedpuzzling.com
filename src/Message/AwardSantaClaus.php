<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Give the buyer of one gift voucher purchase the Santa Claus achievement when the purchase earns it
 * (SantaClausAchievement) - queued (async) after every purchase, and once for the purchases made before it existed
 */
readonly final class AwardSantaClaus
{
    public function __construct(
        public string $voucherPurchaseId,
    ) {
    }
}
