<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * The people of an event a name typed at its online venue is compared with (VenueNameMatcher, docs/features/
 * online-competitions/venue.md §3) - every participant not removed, with what decides whether a name alone may let
 * somebody in: linked to an account, already used (checked in, the link confirmed, an online entry, a check-in taken
 * back or declined before), going. What "used" comes from is told apart for the hosts only: they came (`arrived`), or a
 * host turned them away before (`turnedAway`). `invited`: somebody picked an account for this place and it has not answered
 * (CompetitionJoinInvite) - the place is that account's, never a typed name's. Organiser names only, no player identity - never shown to the guest. One
 * statement.
 *
 * @phpstan-type VenuePerson array{id: string, name: string, linked: bool, used: bool, going: bool, arrived: bool, turnedAway: bool, invited: bool}
 */
readonly final class GetVenueNameCandidates
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<VenuePerson>
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $waitlisted = RegistrationStatus::Waitlisted->value;
        // Who gave every round to a substitute has no place to walk into: a host decides
        $replaced = GetVenueReplacement::sqlIsReplaced('cp.id');
        $played = HasOnlineEntry::condition('entry.id');
        $refused = "'" . VenueCheckInStatus::TakenBack->value . "', '" . VenueCheckInStatus::Declined->value . "'";

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.player_id IS NOT NULL AS linked,
    cp.checked_in_at IS NOT NULL AS arrived,
    EXISTS (
        SELECT 1
        FROM online_check_in_request request
        WHERE request.participant_id = cp.id
            AND request.status IN ({$refused})
    ) AS turned_away,
    (
        cp.checked_in_at IS NOT NULL
        OR cp.online_link_confirmed_at IS NOT NULL
        OR EXISTS (
            SELECT 1
            FROM competition_participant_round entry
            WHERE entry.participant_id = cp.id AND {$played}
        )
        OR EXISTS (
            SELECT 1
            FROM online_check_in_request request
            WHERE request.participant_id = cp.id
                AND request.status IN ({$refused})
        )
        OR {$replaced}
    ) AS used,
    EXISTS (
        SELECT 1
        FROM competition_join_invite invite
        INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id
        WHERE place.participant_id = cp.id AND invite.answered_at IS NULL
    ) AS invited,
    cp.registration_status IS DISTINCT FROM '{$waitlisted}' AS going
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => strtolower($competitionId)],
        );

        $candidates = [];

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, linked: bool, used: bool, going: bool, arrived: bool, turned_away: bool, invited: bool} $row */
            $candidates[] = [
                'id' => strtolower($row['id']),
                'name' => $row['name'],
                'linked' => (bool) $row['linked'],
                'used' => (bool) $row['used'],
                'going' => (bool) $row['going'],
                'arrived' => (bool) $row['arrived'],
                'turnedAway' => (bool) $row['turned_away'],
                'invited' => (bool) $row['invited'],
            ];
        }

        return $candidates;
    }
}
