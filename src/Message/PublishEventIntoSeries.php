<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Publish" on the creation wizard's Review with one of the organiser's series chosen: the draft becomes a date of the
 * series (MoveEventToSeries) and is published (PublishCompetition) in one transaction. Moved first - an edition's
 * approval is its series', so no admin is e-mailed about it.
 */
readonly final class PublishEventIntoSeries implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $targetSeriesId,
        public string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
