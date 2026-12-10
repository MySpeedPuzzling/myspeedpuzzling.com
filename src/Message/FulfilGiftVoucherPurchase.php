<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Turn a paid gift voucher checkout into vouchers (docs/features/gift-vouchers.md "Flow" 3). Sent by the Stripe webhook
 * (`checkout.session.completed` / `async_payment_succeeded`) and by the success page - whichever comes first does the
 * work, the other finds it done. Handled outside a transaction: it reads the session from Stripe, the write is
 * RecordGiftVoucherPurchase.
 */
readonly final class FulfilGiftVoucherPurchase implements HandledOutsideTransaction
{
    public function __construct(
        public string $checkoutSessionId,
    ) {
    }
}
