<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What JoinOnlineRound did (docs/features/online-competitions/join-link.md §3.4): the joiner's participant and their
 * personal link (null while waitlisted - a waitlisted person does not compete and gets no link). The "You're in" page
 * reads everything else (partners' claim links, picks) from the database.
 */
readonly final class OnlineJoinOutcome
{
    public function __construct(
        public string $participantId,
        public string $roundId,
        public null|string $onlineToken,
        public bool $waitlisted,
    ) {
    }
}
