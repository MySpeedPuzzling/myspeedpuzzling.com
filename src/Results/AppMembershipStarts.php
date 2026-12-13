<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class AppMembershipStarts
{
    public function __construct(
        /** BillingSource or `unknown` */
        public string $billedBy,
        public int $started,
        /** Of those, the player had an app by then */
        public int $hadApp,
        /** Of those with an app, they knew the website first */
        public int $movedFromWeb,
        /** Not a beginning: a paying player whose membership is billed by this one now, by another one before */
        public int $changedBiller,
    ) {
    }
}
