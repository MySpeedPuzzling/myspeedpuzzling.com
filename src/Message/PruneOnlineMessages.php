<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Deletes the online rounds' messages (to the hosts and the hosts' own) older than the retention - a daily cron
 * (venue.md §1: the venue's chat and messages are kept 30 days)
 */
readonly final class PruneOnlineMessages
{
    public function __construct(
        public int $retentionDays = 30,
    ) {
    }
}
