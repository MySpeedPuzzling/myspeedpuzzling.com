<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * How many people wait at an event's check-in for a host's answer (docs/features/online-competitions/venue.md §3) - one
 * statement, for the control room and its live line. The same people the Check-ins page lists as waiting
 * (GetVenueAttendance); the event's Overview counts them in its own statement (GetEventSetupFacts). Organiser pages only -
 * the caller checked ONLINE_ROUNDS_MANAGE.
 */
readonly final class GetVenueCheckInsWaiting
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return null|int null = the event's organisation has no online venue, so nobody can check in
     */
    public function ofCompetition(string $competitionId): null|int
    {
        if (Uuid::isValid($competitionId) === false) {
            return null;
        }

        $waiting = self::countSql('c.id');
        $count = $this->database->fetchOne(
            <<<SQL
SELECT {$waiting}
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN online_venue v ON v.organization_id = COALESCE(c.organization_id, cs.organization_id)
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );

        return is_numeric($count) ? (int) $count : null;
    }

    /**
     * The count for a statement over events
     */
    public static function countSql(string $competitionIdColumn): string
    {
        $pending = VenueCheckInStatus::Pending->value;

        return "(SELECT COUNT(*) FROM online_check_in_request waiting WHERE waiting.competition_id = {$competitionIdColumn} AND waiting.status = '{$pending}')";
    }
}
