<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use InvalidArgumentException;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Add existing events" of a series (docs/features/organizations/README.md "Restructuring tools"): several events moved
 * into it by MoveEventToSeries each, in one transaction - one refused moves none (EventRefusedBySeries names it). Holds
 * every event's participants lock until the commit.
 */
readonly final class MoveEventsToSeries implements SerializedByLocks
{
    public const int MAX = 100;

    /** @var non-empty-list<string> */
    public array $competitionIds;

    /**
     * @param list<string> $competitionIds each event once, whatever the case of its id
     */
    public function __construct(
        array $competitionIds,
        public string $targetSeriesId,
        public string $actingPlayerId,
    ) {
        $competitionIds = array_values(array_unique(array_map(strtolower(...), $competitionIds)));

        if ($competitionIds === [] || count($competitionIds) > self::MAX) {
            throw new InvalidArgumentException(sprintf('Move 1 to %d events at once.', self::MAX));
        }

        // One order for everybody: two moves of the same events never wait for each other's locks
        sort($competitionIds);

        $this->competitionIds = $competitionIds;
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionIds[0]);
    }

    public function moreLockKeys(): array
    {
        return array_map(CompetitionParticipantsLock::key(...), array_slice($this->competitionIds, 1));
    }
}
