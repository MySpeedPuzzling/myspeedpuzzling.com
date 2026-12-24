<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Registrations without an account at an event that lost its date (docs/features/competitions-management/registration.md
 * "Deleting") - there is no last day to count from, and their addresses must not stay for ever. They go at the later of two
 * days: a number of days after the event's last round, and KEEP_MONTHS after the person's own confirmation - a postponed
 * event often keeps its rounds on their old days, and its people must not lose their links before it finds a new one.
 */
readonly final class GetGuestRegistrationsWithoutEventDate
{
    public const int KEEP_MONTHS = 12;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param int $days after the last round's day - a day more, so it is over in every zone, and a round of a week whose day
     *                  is not known (`day_known`) counts from the end of the week
     *
     * @return list<string> ids
     */
    public function toForget(int $days): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT gr.id
FROM guest_registration gr
INNER JOIN competition c ON c.id = gr.competition_id
LEFT JOIN LATERAL (
    SELECT MAX(cr.starts_at + CASE WHEN cr.day_known THEN INTERVAL '0 days' ELSE INTERVAL '6 days' END) AS last_day
    FROM competition_round cr
    WHERE cr.competition_id = c.id
) rounds ON TRUE
WHERE c.date_from IS NULL
    AND c.date_to IS NULL
    AND gr.confirmed_at IS NOT NULL
    AND gr.confirmed_at < CAST(:now AS timestamp) - CAST(:months AS integer) * INTERVAL '1 month'
    AND (rounds.last_day IS NULL OR rounds.last_day < CAST(:now AS timestamp) - CAST(:days AS integer) * INTERVAL '1 day')
ORDER BY gr.id
SQL,
            ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'days' => $days + 1, 'months' => self::KEEP_MONTHS],
        );

        return $ids;
    }
}
