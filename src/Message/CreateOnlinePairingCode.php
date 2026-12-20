<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A pairing code for the participant's personal link (docs/features/online-competitions/venue.md §4) - asked by the
 * first device (`POST /api/compete/{token}/pairing-code`). The handler answers OnlinePairingCodeIssued (HandledStamp):
 * the code itself, never stored.
 */
readonly final class CreateOnlinePairingCode
{
    public function __construct(
        public string $participantId,
        // The device that shows the code
        public string $deviceId,
    ) {
    }
}
