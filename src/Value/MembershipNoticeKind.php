<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the one notice of the membership page says, the most important first (MembershipNotice::choose()).
 */
enum MembershipNoticeKind: string
{
    case PaymentProblem = 'payment_problem';
    case SecondSubscription = 'second_subscription';
    /** Bought at a discount the player has no voucher for: charged, but it gives no membership */
    case DiscountNotAllowed = 'discount_not_allowed';
    case PurchasePending = 'purchase_pending';
}
