<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Carries the people of a round's pairs/teams to the same pairs/teams of the event's other rounds: the partners typed
 * into one night of a league are added to the other nights (docs/features/competitions-management/
 * participants-spreadsheet.md "People to other rounds"). Only adds missing people - nobody is moved or removed, no
 * result, table, division or name changes; whatever is not clear is left out with a reason (RoundPeopleSkipReason).
 * Sent again, it adds nobody twice.
 *
 * Handled by CopyRoundPeopleHandler → CopiedRoundPeople; the write is one ApplyParticipantSheetChanges inside, under
 * the same event lock.
 */
readonly final class CopyRoundPeople implements SerializedByLock
{
    /**
     * @param null|list<string> $targetRoundIds null = every other round of the event in the round's category
     * @param null|list<string> $onlyParticipantIds only these people (the sheet's offer right after adding somebody),
     *                                              null = everybody of the round
     */
    public function __construct(
        // The event the caller was authorised on - every round must be one of its
        public string $competitionId,
        public string $roundId,
        public null|array $targetRoundIds,
        public string $actingPlayerId,
        public bool $dryRun,
        public null|array $onlyParticipantIds = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
