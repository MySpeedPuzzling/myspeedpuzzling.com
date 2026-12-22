<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Who a player's account remembers as the one who sent them
 */
final readonly class PendingReferralAffiliate
{
    public function __construct(
        public string $playerId,
        public string $code,
        public null|string $name,
    ) {
    }
}
