<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * The hosts' attendance view of an event at the online venue (docs/features/online-competitions/venue.md §3) - organiser
 * tooling behind ONLINE_ROUNDS_MANAGE: the check-ins waiting for an answer (each with the participants its name may be,
 * VenueNameMatcher), and every person going with their arrival (`checkedInAt`). Organiser names only, a linked account is
 * a mark - no profile's identity, so nothing to withhold. Three statements.
 */
readonly final class GetVenueAttendance
{
    public function __construct(
        private Connection $database,
        private GetVenueNameCandidates $getVenueNameCandidates,
    ) {
    }

    /**
     * @return array{waiting: list<VenueWaitingCheckIn>, people: list<VenueAttendanceRow>}
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return ['waiting' => [], 'people' => []];
        }

        $competitionId = strtolower($competitionId);
        $going = CompetitionParticipantGoing::sql('cp');
        $joinLink = ParticipantSource::JoinLink->value;
        $viaJoinLink = ParticipantLinkMethod::JoinLink->value;

        $people = [];

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.checked_in_at,
    cp.player_id IS NOT NULL AS has_account,
    (
        cp.source = '{$joinLink}'
        OR cp.connected_via = '{$viaJoinLink}'
        OR EXISTS (SELECT 1 FROM online_check_in_request r WHERE r.participant_id = cp.id AND r.created_participant)
    ) AS not_on_list
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND {$going}
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => $competitionId],
        );

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, checked_in_at: null|string, has_account: bool, not_on_list: bool} $row */
            $people[] = new VenueAttendanceRow(
                participantId: strtolower($row['id']),
                name: $row['name'],
                checkedInAt: $row['checked_in_at'] !== null ? new DateTimeImmutable($row['checked_in_at']) : null,
                hasAccount: (bool) $row['has_account'],
                notOnList: (bool) $row['not_on_list'],
            );
        }

        $pending = $this->database->fetchAllAssociative(
            'SELECT id, typed_name, player_id IS NOT NULL AS signed_in, instead_of_name, created_at
             FROM online_check_in_request
             WHERE competition_id = :competitionId AND status = :pending
             ORDER BY created_at, id',
            ['competitionId' => $competitionId, 'pending' => VenueCheckInStatus::Pending->value],
        );

        $waiting = [];
        $candidates = $pending === [] ? [] : $this->getVenueNameCandidates->ofCompetition($competitionId);

        foreach ($pending as $row) {
            /** @var array{id: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string} $row */
            $matches = VenueNameMatcher::matchAmong($candidates, $row['instead_of_name'] ?? $row['typed_name']);
            $waiting[] = new VenueWaitingCheckIn(
                id: strtolower($row['id']),
                typedName: $row['typed_name'],
                signedIn: (bool) $row['signed_in'],
                insteadOfName: $row['instead_of_name'],
                candidates: $matches->all(),
                createdAt: new DateTimeImmutable($row['created_at']),
            );
        }

        return ['waiting' => $waiting, 'people' => $people];
    }
}
