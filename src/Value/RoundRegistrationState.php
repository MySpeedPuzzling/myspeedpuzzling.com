<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * THE rule that reads a person's entry in a round and what they asked for there together
 * (docs/features/competitions-management/registration.md "Per round"): the entry decides. With one the person holds a
 * place - paid when the registration says so, else reserved; without one they wait when the registration says so, and
 * otherwise are not in the round. So a change of the entries (the sheet, an import, a substitute) never disagrees with it.
 */
final readonly class RoundRegistrationState
{
    public static function of(bool $hasEntry, null|RegistrationStatus $registration): null|RegistrationStatus
    {
        if ($hasEntry) {
            return $registration === RegistrationStatus::Paid ? RegistrationStatus::Paid : RegistrationStatus::Reserved;
        }

        return $registration === RegistrationStatus::Waitlisted ? RegistrationStatus::Waitlisted : null;
    }

    /**
     * Waiting for the round, as SQL - $registration and $participant are the aliases of its competition_round_registration
     * and competition_participant rows
     */
    public static function sqlIsWaiting(string $registration, string $participant): string
    {
        $waitlisted = RegistrationStatus::Waitlisted->value;

        return <<<SQL
({$registration}.status = '{$waitlisted}'
    AND {$participant}.deleted_at IS NULL
    AND NOT EXISTS (
        SELECT 1
        FROM competition_participant_round held
        WHERE held.participant_id = {$registration}.participant_id AND held.round_id = {$registration}.round_id
    ))
SQL;
    }
}
