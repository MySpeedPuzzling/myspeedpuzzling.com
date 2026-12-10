<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Admin voucher list filter: a voucher bought as a gift (has a purchase) or issued by us (admin, campaigns)
 */
enum VoucherOrigin: string
{
    case All = 'all';
    case Bought = 'bought';
    case Issued = 'issued';

    public function sqlCondition(): string
    {
        return match ($this) {
            self::All => 'TRUE',
            self::Bought => 'v.purchase_id IS NOT NULL',
            self::Issued => 'v.purchase_id IS NULL',
        };
    }
}
