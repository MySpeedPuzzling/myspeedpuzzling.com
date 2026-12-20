<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The event's participants changed: its open online pages read again who is who (as SignalOnlinePeopleChanged does for
 * one player's own change) and the lounge - who is in a round that runs is solving now, not in the lounge. **Every
 * handler that puts people into a round, moves them or takes them out sends it, once per change**: the participants sheet
 * (also a copy of a round's people, a league's roster and the internal API), the import, the join link and the venue door,
 * a team invite, "I'm going" again with the old places, leaving, a spot for somebody on the waitlist, advancing the
 * qualified, the results desk's new entry and "take out of the round" (OnlineRoundEntrantsSignalTest), a host's yes to
 * somebody who asked to solve in advance (AdvanceRunInLoungeTest), an account linked to a name of the event - and a round's
 * start or time limit saved anew, which may make an ended round run again.
 *
 * `$boardToo`: the live boards of its online rounds are told as well (`online.board`, OnlineBoardSignal) - not by the
 * results tools, whose controllers tell the board of their round (OfficialResultsLiveUpdates).
 *
 * Whoever came into a pair or team with a solve recorded in advance, or whose account did, has their lounge camera switched
 * off for good here (AdvanceCameraOff) - so a new way into a line-up needs this signal and nothing else.
 * `$camerasToo` false: sent by what switches them off itself (SignalAdvanceRunMovedHandler).
 *
 * Dispatched with DispatchAfterCurrentBusStamp: handled after the change committed. Never fails the change.
 */
readonly final class SignalOnlineEventPeopleChanged
{
    public function __construct(
        public string $competitionId,
        public bool $boardToo = false,
        public bool $camerasToo = true,
    ) {
    }
}
