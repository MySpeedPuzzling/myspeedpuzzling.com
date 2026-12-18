<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host adds an unofficial result on the results desk (docs/features/online-competitions/venue-parts.md §5): somebody
 * from the event's list ($participantId - their name and account) or names typed ($names), a time or the pieces placed,
 * a note. Accepted at once. Serialised with every participant / official result write of the event: it looks at both.
 */
readonly final class AddUnofficialResult implements SerializedByLock
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public string $resultId,
        public string $competitionId,
        public string $roundId,
        public string $hostPlayerId,
        public null|string $participantId,
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $missingPieces,
        public null|string $note,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
