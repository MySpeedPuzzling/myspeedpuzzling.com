<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Deletes every online-competition evidence object of one competition entry - photos and finish bursts, from object
 * storage and their rows (docs/features/online-competitions/media-consent-withdrawal.md) - after the person withdrew
 * their consent (WithdrawOnlineMediaConsent). The handler answers DeletedParticipantOnlineMedia; again = deletes what is
 * left (the failed ones).
 *
 * Handled outside a transaction: the handler waits for object storage (up to a request per 1,000 objects and store)
 * and only reads - the rows of the deleted objects go through ForgetOnlineMedia.
 */
readonly final class DeleteOnlineMediaOfParticipant implements HandledOutsideTransaction
{
    public function __construct(
        public string $participantId,
        // Only the time-lapse pictures (venue.md §5): "Make my time-lapse" switched off, an account deleted whose entry
        // stays - the evidence stays; nothing found = nothing asked of the stores
        public bool $timelapseOnly = false,
        // With $timelapseOnly: also every picture of their solves recorded in advance (venue-parts.md §7) - an account
        // deleted; the switch alone never takes that evidence away
        public bool $withAdvance = false,
    ) {
    }
}
