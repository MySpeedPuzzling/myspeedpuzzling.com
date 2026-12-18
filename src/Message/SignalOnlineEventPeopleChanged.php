<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The event's participants changed (the participants sheet: a name, a flag, somebody added or removed; somebody joined
 * by the join link or at the venue, a host's answer at the venue door, a partner accepting a team invite): its open
 * online pages read again who is who - as SignalOnlinePeopleChanged does for one player's own change. `$boardToo`: who is
 * entered may have changed too, so the live boards of its online rounds are told as well (`online.board`,
 * OnlineBoardSignal - the sheet tells them itself).
 *
 * Dispatched with DispatchAfterCurrentBusStamp: handled after the change committed. Never fails the change.
 */
readonly final class SignalOnlineEventPeopleChanged
{
    public function __construct(
        public string $competitionId,
        public bool $boardToo = false,
    ) {
    }
}
