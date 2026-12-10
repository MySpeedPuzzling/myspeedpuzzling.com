<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The e-mail beside the CompetitionJoinInvited notification (docs/features/online-competitions/join-link.md D5) - only
 * to a player who keeps e-mails for notifications on; queued after the commit (async).
 */
readonly final class SendCompetitionJoinInviteEmail
{
    public function __construct(
        public string $inviteId,
    ) {
    }
}
