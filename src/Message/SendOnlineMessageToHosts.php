<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A puzzler's message to the hosts from the compete page (docs/features/online-competitions/venue-parts.md §2 "Message
 * the hosts"): `messageId` is the page's (a repeat changes nothing), `kind` done / problem / text, `text` only for a
 * typed one (at most 300 characters), `claimedMs` the tap's moment on the page's synchronised clock. `entryId` the
 * round's entry the link holds now (a pair's/team's holder row) - null: the participant's own entry in the round, if any.
 * The handler answers true when the message is new, false for a repeat - also for the same id sent by two devices at
 * once (the event's participants lock, held until the commit).
 */
readonly final class SendOnlineMessageToHosts implements SerializedByLock
{
    public function __construct(
        public string $messageId,
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public null|string $entryId,
        public string $kind,
        public null|string $text,
        public null|int $claimedMs,
    ) {
    }

    public function lockKey(): string
    {
        // The event's participants lock: the same id from two devices at once is one message, the limits count right
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
