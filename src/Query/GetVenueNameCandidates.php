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
 * back or declined before), going. Organiser names only, no player identity - never shown to the guest. One statement.
 */
readonly final class GetVenueNameCandidates
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{id: string, name: string, linked: bool, used: bool, going: bool}>
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $waitlisted = RegistrationStatus::Waitlisted->value;
        // Who gave every round to a substitute has no place to walk into: a host decides
        $replaced = GetVenueReplacement::sqlIsReplaced('cp.id');
        // A solve recorded in advance is the hosts' secret: "ask a host" for that name alone would tell (venue-parts.md §7)
        $tookPartLive = LiveOnlineEntry::condition('oe');
        $refused = "'" . VenueCheckInStatus::TakenBack->value . "', '" . VenueCheckInStatus::Declined->value . "'";

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.player_id IS NOT NULL AS linked,
    (
        cp.checked_in_at IS NOT NULL
        OR cp.online_link_confirmed_at IS NOT NULL
        OR EXISTS (
            SELECT 1
            FROM online_entry oe
            INNER JOIN competition_participant_round entry ON entry.id = oe.entry_id
            WHERE entry.participant_id = cp.id
                AND {$tookPartLive}
        )
        OR EXISTS (
            SELECT 1
            FROM online_check_in_request request
            WHERE request.participant_id = cp.id
                AND request.status IN ({$refused})
        )
        OR {$replaced}
    ) AS used,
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
            /** @var array{id: string, name: string, linked: bool, used: bool, going: bool} $row */
            $candidates[] = [
                'id' => strtolower($row['id']),
                'name' => $row['name'],
                'linked' => (bool) $row['linked'],
                'used' => (bool) $row['used'],
                'going' => (bool) $row['going'],
            ];
        }

        return $candidates;
    }
}
