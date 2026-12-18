<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The organiser changed the event's participants (the participants sheet: a name, a flag, somebody added or removed):
 * its open online pages read again who is who - as SignalOnlinePeopleChanged does for one player's own change.
 *
 * Dispatched with DispatchAfterCurrentBusStamp: handled after the change committed. Never fails the change.
 */
readonly final class SignalOnlineEventPeopleChanged
{
    public function __construct(
        public string $competitionId,
    ) {
    }
}
