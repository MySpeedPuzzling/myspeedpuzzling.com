<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Anyone with the link can join" switched off (docs/features/online-competitions/join-link.md §3.4): the join link is
 * removed - the shared link stops working at once, switching on again makes a new one. The rounds keep their `join_open`
 * (it means nothing without a link) and whoever joined stays a participant.
 */
readonly final class DisableOnlineJoin
{
    public function __construct(
        public string $competitionId,
    ) {
    }
}
