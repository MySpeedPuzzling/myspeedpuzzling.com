<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A "that guest was me" the player sent, still waiting for the other person.
 */
readonly final class PendingGuestClaim
{
    public function __construct(
        public string $requestId,
        public string $partnerId,
        public string $partnerLabel,
        public string $guestName,
        public DateTimeImmutable $requestedAt,
    ) {
    }
}
