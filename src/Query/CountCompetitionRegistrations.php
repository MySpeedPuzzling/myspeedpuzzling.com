<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CompetitionRegistrationCounts;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * How full an event with managed registration is (docs/features/competitions-management/registration.md): the rows
 * holding a spot (the "going" rule - reserved, paid, and rows without a status) and the waitlist, and the places of pairs and
 * teams nobody has a name for yet. Read inside the participants lock by the registration itself, and by the organiser's settings page.
 */
readonly final class CountCompetitionRegistrations
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $competitionId): CompetitionRegistrationCounts
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $waitlisted = RegistrationStatus::Waitlisted->value;
        $free = TeamPlaces::sqlFree(':competitionId');
        $awaited = TeamPlaces::sqlAwaited(':competitionId');

        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE {$going}) AS spots_taken,
    COUNT(*) FILTER (WHERE cp.deleted_at IS NULL AND cp.registration_status = '{$waitlisted}') AS waitlisted,
    {$free} AS free_team_places,
    {$awaited} AS awaited_team_places
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
SQL;

        /** @var array{spots_taken: int|string, waitlisted: int|string, free_team_places: int|string, awaited_team_places: int|string} $row */
        $row = $this->database
            ->executeQuery($query, ['competitionId' => $competitionId])
            ->fetchAssociative();

        return new CompetitionRegistrationCounts(
            spotsTaken: (int) $row['spots_taken'],
            waitlisted: (int) $row['waitlisted'],
            freeTeamPlaces: (int) $row['free_team_places'],
            awaitedTeamPlaces: (int) $row['awaited_team_places'],
        );
    }

    /**
     * People going who are in no round - what "People choose their rounds" finds when it is switched on
     */
    public function goingWithoutRound(string $competitionId): int
    {
        $going = CompetitionParticipantGoing::sql('cp');

        $count = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(*)
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND {$going}
    AND NOT EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.participant_id = cp.id)
SQL,
            ['competitionId' => $competitionId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }
}
