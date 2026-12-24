<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * An event's "Allow spectators" was turned on or off and committed (ChangeOnlineStageSettingsHandler, venue-parts.md §3
 * "As built: S"): the phones hear of it (their `settings.studio` shows the link to "Watch the stage"), the watch pages
 * read again, and off empties the day's public stage meetings at RealtimeKit - nobody publishes to a key handed out
 * before. Outside any transaction: a RealtimeKit call per meeting.
 */
readonly final class SpectatorsSwitched implements HandledOutsideTransaction
{
    public function __construct(
        public string $competitionId,
        public bool $allowed,
    ) {
    }
}
