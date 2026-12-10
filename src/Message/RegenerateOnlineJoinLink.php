<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A new join link in place of the old one (docs/features/online-competitions/join-link.md §3.4): the old one stops
 * working at once. Nothing when the event has no join link (switched off) - there is nothing to replace.
 */
readonly final class RegenerateOnlineJoinLink
{
    public function __construct(
        public string $competitionId,
    ) {
    }
}
