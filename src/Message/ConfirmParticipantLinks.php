<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The organiser confirms players who picked their own names from the event's list: each link becomes the organiser's
 * (docs/features/competitions-management/participant-linking.md "Confirming a picked name").
 */
readonly final class ConfirmParticipantLinks implements SerializedByLock
{
    /**
     * @param list<array{participantId: string, playerId: string}> $people as the organiser saw them - a row linked to
     *                                                                     another player by now is left alone
     */
    public function __construct(
        // The event the caller was authorised on (COMPETITION_EDIT)
        public string $competitionId,
        public string $actingPlayerId,
        public array $people,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
