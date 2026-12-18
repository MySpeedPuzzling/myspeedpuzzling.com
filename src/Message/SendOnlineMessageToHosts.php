<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A puzzler's message to the hosts from the compete page (docs/features/online-competitions/venue-parts.md §2 "Message
 * the hosts"): `messageId` is the page's (a repeat changes nothing), `kind` done / problem / text, `text` only for a
 * typed one (at most 300 characters), `claimedMs` the tap's moment on the page's synchronised clock. `entryId` the
 * round's entry the link holds now (a pair's/team's holder row) - null: the participant's own entry in the round, if any.
 * The handler answers true when the message is new, false for a repeat.
 */
readonly final class SendOnlineMessageToHosts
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
}
