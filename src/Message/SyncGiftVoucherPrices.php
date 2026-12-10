<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Create the Stripe product and the 4 one-time prices of gift vouchers, or bring them in line with GiftVoucherOffer
 * (`myspeedpuzzling:stripe:sync-gift-voucher-prices`, manual, idempotent - docs/features/gift-vouchers.md "Stripe setup")
 */
readonly final class SyncGiftVoucherPrices
{
    public function __construct(
        public bool $dryRun = false,
    ) {
    }
}
