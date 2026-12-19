<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

/**
 * What a row of the revenue ledger is (docs/features/revenue.md). Money in: the first payment of a subscription, a
 * renewal, a plan change, a gift voucher, anything else. Money out (negative amounts): a refund, a lost dispute - a won
 * dispute comes back as `dispute` with a positive amount. `fee` = Stripe's own charges billed apart from a payment
 * (Billing usage fee, invoicing): no money in, only `fee_czk` - "after fees" stays exact.
 */
enum RevenuePaymentKind: string
{
    case New = 'new';
    case Renewal = 'renewal';
    case Change = 'change';
    case Voucher = 'voucher';
    case Other = 'other';
    case Refund = 'refund';
    case Dispute = 'dispute';
    case Fee = 'fee';

    public function isMoneyBack(): bool
    {
        return $this === self::Refund || $this === self::Dispute;
    }
}
