<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Brings the profile in line with an online round's official result of a participant's entry (docs/features/
 * online-competitions/venue-parts.md §1 "The result goes to the profile"): adds it (an ordinary result, or a hidden one
 * while the organiser keeps the puzzle secret), follows a correction, takes it off again ("Keep puzzling", the switch
 * turned off) and applies the window's answers (first try, the photo) - each only while the player has not touched the
 * result. Nothing is decided when it is queued: the handler reads everything again.
 *
 * Queued after the commit by OnlineResultConfirmation (every confirmed or withdrawn online result), by the switch and
 * the window's answers (ChangeOnlineResultToProfile, AnswerOnlineResultWindow), by a host's change of a result at the
 * desk (OnlineDeskResultToProfile) and, for every entry of a round whose results are published, by QueueOnlineResultsToProfileWhenPublished (results entered at the desk).
 * Asynchronous and outside a transaction: it reads the photo from the store, and every write is a message of its own -
 * the existing add, edit and delete messages, then RecordOnlineProfileResult. A refusal never fails the confirmation.
 */
readonly final class AddOnlineResultToProfile implements HandledOutsideTransaction
{
    public function __construct(
        public string $roundId,
        // Any participant of the entry - a pair's/team's member stands for the whole entry
        public string $participantId,
    ) {
    }
}
