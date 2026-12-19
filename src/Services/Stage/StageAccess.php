<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;

/**
 * Who may see the stage now (docs/features/online-competitions/venue-parts.md §3 "Who sees what") - asked on every read
 * of `/api/compete/{token}/stage`, never once per page (#1053's lesson). Null = they may; else why not:
 *
 * - `taken_out`: taken out or banned for the rest of the event (LoungeAccess::isTakenOut(), LiveVideoBan) - no stage;
 * - `closed`: a host closed the lounge, or the day's venue is over (LoungeDay::closesAt()). Unlike the lounge, the stage
 *   is there **before** the first start - "the stage above the clock in the lobby" (§3);
 * - `still_solving`: "During the round: no picture" (§3) - entered in the link's running round without a standing
 *   finish (LoungeAccess::isStillSolving(), the lounge's own rule). The page asks for no stage then anyway (SCREENS);
 *   the server refuses too, so no page can be made to.
 */
final readonly class StageAccess
{
    public function __construct(
        private LoungeAccess $loungeAccess,
        private ClockInterface $clock,
    ) {
    }

    public function refusal(OnlineAccessContext $access, LoungeDay $day): null|string
    {
        if ($this->loungeAccess->isTakenOut($access->participant)) {
            return 'taken_out';
        }

        if ($day->lounge?->closedAt !== null || $this->clock->now() >= $day->closesAt()) {
            return 'closed';
        }

        if ($this->loungeAccess->isStillSolving($access->participant, $access->round, $access->entry !== null, clock: $access->clock)) {
            return 'still_solving';
        }

        return null;
    }
}
