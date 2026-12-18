<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\UnofficialResultAnswer;

/**
 * A host's answer to an unofficial result on the results desk (venue-parts.md §5): Accept, Refuse, or Correct (the names
 * and the result as given here, then accepted). A signed-in sender is told by a notification.
 */
readonly final class AnswerUnofficialResult implements SerializedByLock
{
    /**
     * @param null|list<string> $names Correct only
     */
    public function __construct(
        public string $resultId,
        public string $competitionId,
        public string $roundId,
        public string $hostPlayerId,
        public UnofficialResultAnswer $answer,
        public null|array $names = null,
        public null|int $seconds = null,
        public null|int $piecesPlaced = null,
        public null|int $missingPieces = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
