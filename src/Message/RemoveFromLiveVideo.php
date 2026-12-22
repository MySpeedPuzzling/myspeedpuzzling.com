<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Takes people out of the live video rooms of an event (every one, or the one of `scope`) at RealtimeKit (a ban, docs/features/online-competitions/
 * venue.md §2.3): their participants there are deleted - every connected device is out at once, every key of theirs
 * refused - and forgotten here (ForgetLiveVideoMember, its own transaction). Outside any transaction: a RealtimeKit
 * call per room.
 */
readonly final class RemoveFromLiveVideo implements HandledOutsideTransaction
{
    public function __construct(
        public string $competitionId,
        /** @var list<string> participants of the event */
        public array $participantIds,
        // Only the room of this scope (LiveVideoScope) - null: every room of the event
        public null|string $scope = null,
        /** @var list<string> hosts (`h:{random}`) in the room of `scope` - a host who left a table (F3) */
        public array $hostIdentities = [],
        // Everybody in the room of `scope` (a table that closed)
        public bool $everybody = false,
    ) {
    }
}
