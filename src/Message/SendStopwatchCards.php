<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A stopwatch changed: the other phones that show it on their lock screen hear of it
 * (docs/features/mobile-apps/push-notifications.md "Lock screen cards: which phones hear of a change")
 */
readonly final class SendStopwatchCards
{
    public function __construct(
        public string $stopwatchId,
        // Whose stopwatch it is
        public string $playerId,
        // The phone that made the change: its own page told it already, with the moment of the tap
        public null|string $exceptInstallationId,
        // Of a stopwatch that was deleted: nothing is left to count it from
        public null|int $lastRevision = null,
    ) {
    }
}
