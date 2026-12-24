<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "I have not finished" at time-up (`timeup.stopped`) that was not taken back (OnlineExtraTime::standingStop(),
 * docs/features/online-competitions/extra-time.md)
 */
final readonly class OnlineTimeUpStop
{
    public function __construct(
        public string $eventId,
        // The moment the phone says it was tapped
        public int $momentMs,
        // When the server first got it - its own clock, never something a device says
        public int $receivedAtMs,
    ) {
    }

    /**
     * Reached the server more than OnlineAutoConfirmTiming::MAX_LATE_MS after the moment it claims: a host decides
     * (OnlineLateReport), it never counts as stopping at the limit by itself
     */
    public function isLate(): bool
    {
        return $this->receivedAtMs - $this->momentMs > OnlineAutoConfirmTiming::MAX_LATE_MS;
    }
}
