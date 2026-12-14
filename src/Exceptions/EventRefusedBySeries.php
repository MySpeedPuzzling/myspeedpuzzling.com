<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * One of several events cannot move into the series (MoveEventsToSeries) - none was moved. Names the event, so the
 * organiser knows which one to leave out.
 */
final class EventRefusedBySeries extends ConflictHttpException
{
    public function __construct(
        readonly public string $eventName,
        readonly public EditionNotMovableIntoDraft|OnlineTimingInUse|RejectedEventNotMovable $reason,
    ) {
        parent::__construct(sprintf('"%s": %s', $eventName, $reason->getMessage()), $reason);
    }
}
