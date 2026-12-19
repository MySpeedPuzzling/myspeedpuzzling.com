<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * The events whose stage is over for good (venue-parts.md §3 "Data": slides are deleted 30 days after the event):
 * events with slides or a stage whose end - the latest planned end of their rounds (start + limit), else their last
 * day, else their first - lies before the cutoff. An event without any date keeps its deck.
 */
readonly final class GetExpiredOnlineSlides
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string> competition ids
     */
    public function competitionIds(DateTimeImmutable $cutoff): array
    {
        $query = <<<SQL
SELECT c.id
FROM competition c
WHERE (EXISTS (SELECT 1 FROM online_slide s WHERE s.competition_id = c.id) OR EXISTS (SELECT 1 FROM online_stage st WHERE st.competition_id = c.id))
  AND COALESCE(
        (SELECT MAX(r.starts_at + make_interval(mins => COALESCE(r.minutes_limit, 0))) FROM competition_round r WHERE r.competition_id = c.id),
        c.date_to::timestamp,
        c.date_from::timestamp
      ) < :cutoff
SQL;

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery($query, ['cutoff' => $cutoff->format('Y-m-d H:i:s')])->fetchFirstColumn();

        return $ids;
    }
}
