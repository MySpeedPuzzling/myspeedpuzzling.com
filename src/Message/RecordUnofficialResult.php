<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The write of a sent time (SendUnofficialResult - only its handler dispatches this): every rule checked and the row
 * written under the event's participants lock, in one transaction. $photoPath = the object SendUnofficialResultHandler
 * stored before (outside the lock), null = no new photo; when this fails the object is deleted again.
 */
readonly final class RecordUnofficialResult implements SerializedByLock
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public string $resultId,
        public string $venueId,
        public string $competitionId,
        public string $roundId,
        public string $passcode,
        public null|string $playerId,
        public string $senderKey,
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|string $note,
        public null|string $photoPath,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
