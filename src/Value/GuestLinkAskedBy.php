<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who started "this guest is that player" (docs/features/pairs-and-teams/guest-claims.md). The one who did not
 * start it answers:
 *
 * - `member` - a member of the pairs/teams ("They have an account now" on the Guests tab) asks the player;
 *   the player answers.
 * - `guest` - the player says "that guest was me" ("Find results with you"); the member answers, because the
 *   results are theirs.
 */
enum GuestLinkAskedBy: string
{
    case Member = 'member';
    case Guest = 'guest';
}
