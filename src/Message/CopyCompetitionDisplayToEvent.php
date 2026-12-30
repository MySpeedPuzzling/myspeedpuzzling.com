<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * A copy of a display in another event (displays.md "Use a display from another event"): its design with files of its
 * own, a new link, the current round. The caller asked the voter about both events. Outside a transaction, because up to
 * 30 pictures are copied in the storage first - the row is AddCopiedCompetitionDisplay's.
 *
 * $showLiveResults: the organiser's yes that this event's results may be seen before they are published - without it the
 * copy shows them once they are.
 */
readonly final class CopyCompetitionDisplayToEvent implements HandledOutsideTransaction
{
    public function __construct(
        public string $sourceDisplayId,
        public string $targetCompetitionId,
        public UuidInterface $newDisplayId,
        // Its name when the event has a display of the source's name already ("Hall A (copy)")
        public string $nameWhenTaken,
        public bool $showLiveResults,
        public null|string $actorPlayerId,
    ) {
    }
}
