<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The people of a deleted event's live video rooms go at RealtimeKit too. Its rooms are deleted here with the event, so
 * nothing but this message knows the meetings any more (PruneLiveVideoPeople would never find them).
 *
 * Dispatched with DispatchAfterCurrentBusStamp and routed async (the DeleteEventPhotoFiles pattern): it goes out once
 * the deletion committed. A failure is Messenger's to retry.
 */
readonly final class DeleteLiveVideoPeopleOfDeletedEvent implements HandledOutsideTransaction
{
    /**
     * @param list<string> $meetingIds
     */
    public function __construct(
        public array $meetingIds,
    ) {
    }
}
