<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ReferralSource;

/**
 * A signed-in player came through a referral link or typed a code (docs/features/referral-program.md)
 */
readonly final class RememberReferral implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $code,
        public ReferralSource $source,
        /** When it happened; null = not known (an old cookie) - then it never replaces what the account remembers */
        public null|DateTimeImmutable $at,
    ) {
    }

    public function lockKey(): string
    {
        return 'pending-referral-' . $this->playerId;
    }
}
