<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Anyone with the link can join" switched on (docs/features/online-competitions/join-link.md §3.4): the event gets its
 * join link when it has none (a link that exists stays - idempotent), and when no online round of the event is offered
 * on it yet, every online round whose clock has not ended is (`join_open`, closes at the start - D6). The caller
 * authorised ONLINE_ROUNDS_MANAGE on the competition. Stream W's wizard calls it after EnableOnlineRound in the same
 * transaction.
 */
readonly final class EnableOnlineJoin
{
    public function __construct(
        public string $competitionId,
    ) {
    }
}
