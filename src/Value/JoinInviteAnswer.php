<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The picked player's answer to a co-puzzler pick on the join link (CompetitionJoinInvite,
 * docs/features/online-competitions/join-link.md D5, §3.4) - no answer yet = null on the invite
 */
enum JoinInviteAnswer: string
{
    case Accepted = 'accepted';
    case Declined = 'declined';
}
