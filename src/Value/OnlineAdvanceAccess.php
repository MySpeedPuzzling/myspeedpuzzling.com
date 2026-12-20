<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who may solve a round in advance (docs/features/online-competitions/venue-parts.md §7): nobody, the people the hosts
 * ticked (OnlineAdvancePermission), whoever a host let in through the round's private address (the same permission), or
 * everybody entered in the round. Permissions given before a narrower choice stay in the table and count again when the
 * choice allows them; a run that has started is never taken away (AdvanceSolving).
 */
enum OnlineAdvanceAccess: string
{
    case Off = 'off';
    case Chosen = 'chosen';
    case Link = 'link';
    case Everybody = 'everybody';

    /**
     * How many may start is limited only where the hosts do not pick the people one by one
     */
    public function mayBeLimited(): bool
    {
        return $this === self::Link || $this === self::Everybody;
    }
}
