<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who waits for a round (docs/features/competitions-management/registration.md "Per round"): they have a turn in its queue
 * and no place - an entry (CompetitionParticipantRound) is the place, whatever the queue still says.
 */
final readonly class RoundRegistrationState
{
    /**
     * As SQL - $registration and $participant are the aliases of its competition_round_registration and
     * competition_participant rows
     */
    public static function sqlIsWaiting(string $registration, string $participant): string
    {
        return <<<SQL
({$registration}.waiting_since IS NOT NULL
    AND {$participant}.deleted_at IS NULL
    AND NOT EXISTS (
        SELECT 1
        FROM competition_participant_round held
        WHERE held.participant_id = {$registration}.participant_id AND held.round_id = {$registration}.round_id
    ))
SQL;
    }
}
