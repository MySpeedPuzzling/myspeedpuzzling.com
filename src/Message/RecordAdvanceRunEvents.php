<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * What the page of a solve recorded in advance did - Done, its undo, the pieces at the end, the camera lost, a picture
 * uploaded … (docs/features/online-competitions/venue-parts.md §7, `FinishAdvanceRun` of the plan and all the rest): the
 * event outbox of a live round, into a table of its own.
 */
readonly final class RecordAdvanceRunEvents implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public string $deviceId,
        /** @var list<array<string, mixed>> the events as the phone sent them */
        public array $events,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
