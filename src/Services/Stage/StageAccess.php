<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;

/**
 * Who may see the stage now (docs/features/online-competitions/venue-parts.md §3 "Who sees what") - asked on every read
 * of `/api/compete/{token}/stage`, never once per page (#1053's lesson); taking somebody out or banning them sends
 * `online.stage` after the commit, so their page reads again at once. Null = they may; else why not:
 *
 * - `taken_out`: taken out or banned for the rest of the event (LoungeAccess::isTakenOut(), LiveVideoBan) - no stage;
 * - `closed`: the day is over (LoungeDay::closesAt()). A host closing the lounge ends its chat, voices and cameras only -
 *   the stage runs on until a host takes it off air or the day ends, e.g. for the winners and the goodbye (Jan,
 *   2026-12-19). Unlike the lounge, the stage is there **before** the first start - "the stage above the clock in the
 *   lobby" (§3). The venue's door (`online_venue.is_open`) is about checking in and never gates the stage;
 * - `still_solving`: "During the round: no picture" (§3) - entered in the link's running round without a standing
 *   finish (LoungeAccess::isStillSolving(), the lounge's own rule). The page asks for no stage then anyway (SCREENS);
 *   the server refuses too, so no page can be made to. Their answer says one thing of it: whether the hosts are on air
 *   (`live`), for "Hear the talk".
 */
final readonly class StageAccess
{
    public const string STILL_SOLVING = 'still_solving';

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

        if ($this->clock->now() >= $day->closesAt()) {
            return 'closed';
        }

        if ($this->loungeAccess->isStillSolving($access->participant, $access->round, $access->entry !== null, clock: $access->clock)) {
            return self::STILL_SOLVING;
        }

        return null;
    }
}
