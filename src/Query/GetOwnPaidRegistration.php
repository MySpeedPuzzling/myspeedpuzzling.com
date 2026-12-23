<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * THE rule of "their own paid registration", which nobody lets go of without the player's explicit yes
 * (docs/features/competitions-management/registration.md, `release_paid`): the player's own row, on an event that manages
 * registration (a paid status left from before means nothing there), paid as a whole or - where people choose their rounds
 * - for any of them, also for one they chose themselves on a name of the organiser's list, and after the choice was
 * switched off (the payment is kept for when it is on again). Read by every claim (ParticipantClaims,
 * ClaimParticipantByToken), the pages that ask for the yes (the claim page, "Change name") and the approval of a claim in
 * the participants sheet.
 */
readonly final class GetOwnPaidRegistration
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Any live row of the player at the event besides $exceptParticipantId - read from the database as it is now, so a
     * caller under the event's lock sees a payment noted after its request began
     */
    public function isHeldBy(string $playerId, string $competitionId, null|string $exceptParticipantId = null): bool
    {
        $isPaid = self::sql('cp', 'c');

        return (bool) $this->database->fetchOne(
            <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant cp
    INNER JOIN competition c ON c.id = cp.competition_id
    WHERE cp.competition_id = :competitionId
        AND cp.player_id = :playerId
        AND cp.deleted_at IS NULL
        AND cp.id IS DISTINCT FROM CAST(:exceptId AS uuid)
        AND {$isPaid}
)
SQL,
            ['competitionId' => $competitionId, 'playerId' => $playerId, 'exceptId' => $exceptParticipantId],
        );
    }

    /** $participant and $competition are the aliases of the row and its event */
    public static function sql(string $participant, string $competition): string
    {
        $paid = RegistrationStatus::Paid->value;
        $selfJoined = ParticipantSource::SelfJoined->value;

        return <<<SQL
({$competition}.registration_managed
    AND (
        ({$participant}.source = '{$selfJoined}' AND COALESCE({$participant}.registration_status = '{$paid}', false))
        OR EXISTS (
            SELECT 1
            FROM competition_round_registration paid_round
            WHERE paid_round.participant_id = {$participant}.id AND paid_round.paid_at IS NOT NULL
                AND ({$participant}.source = '{$selfJoined}' OR paid_round.registered_at IS NOT NULL)
        )
    ))
SQL;
    }
}
