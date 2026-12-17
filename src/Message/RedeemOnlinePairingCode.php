<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A second device typed a pairing code at `/pair` (docs/features/online-competitions/venue.md §4). The handler answers
 * the participant's personal link token (HandledStamp) and uses the code up - or throws OnlinePairingCodeNotUsable,
 * whatever the reason (unknown, expired, used, a link made anew). The code lives in memory only.
 */
readonly final class RedeemOnlinePairingCode
{
    public function __construct(
        public string $code,
        // The device that typed it - null: its page did not say, it gets the link but is paired with nothing
        public null|string $deviceId,
    ) {
    }
}
