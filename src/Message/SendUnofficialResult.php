<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Somebody who did not take part live sends their time from the venue's page (docs/features/online-competitions/
 * venue-parts.md §5 "Steps of the absent one"): the passcode is the ticket, a signed-in player is known by $playerId
 * (their account's row), a guest by $senderKey - the secret their browser keeps (UnofficialResultSenderCookie), which
 * also finds their earlier one to change. $names: the sender first, a pair's / team's others after. A time or the pieces
 * placed, an optional photo and a note for the hosts. Waits for a host. Serialised with every participant / official
 * result write of the event.
 */
readonly final class SendUnofficialResult implements SerializedByLock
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
        public null|UploadedFile $photo,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
