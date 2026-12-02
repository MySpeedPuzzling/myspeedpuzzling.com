<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\VoucherType;

readonly final class ClaimVoucherResult
{
    public function __construct(
        public bool $success,
        public VoucherType $voucherType,
        public bool $redirectToMembership,
        public null|int $percentageDiscount = null,
        public null|int $freeMonths = null,
        /** The membership is billed by an in-app store, which we cannot stop or extend (review S1, H §13.4) */
        public null|StoreKind $billedByStore = null,
    ) {
    }
}
