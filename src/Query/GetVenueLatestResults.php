<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * The round behind an online venue's lasting results link `/play/{slug}/results` (docs/features/online-competitions/
 * venue.md §8): of the organisation's online events (its own and its series' editions, EventIsOnline) that are publicly
 * visible, the round that publicly shows official results (GetPublishedRoundResults::sqlShowsOfficialResults()) and
 * started last. Null: none yet. One statement, no player.
 */
readonly final class GetVenueLatestResults
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return null|array{competitionSlug: string, seriesSlug: null|string, roundSlug: string}
     */
    public function ofOrganization(string $organizationId): null|array
    {
        if (Uuid::isValid($organizationId) === false) {
            return null;
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $online = EventIsOnline::sql('c', 'cs');
        $shows = GetPublishedRoundResults::sqlShowsOfficialResults('cr');

        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT c.slug AS competition_slug, cs.slug AS series_slug, cr.slug AS round_slug
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE (c.organization_id = :organizationId OR cs.organization_id = :organizationId)
    AND {$visible}
    AND {$online}
    AND c.slug IS NOT NULL
    AND cr.slug IS NOT NULL
    AND (c.series_id IS NULL OR cs.slug IS NOT NULL)
    AND {$shows}
ORDER BY cr.starts_at DESC, cr.id DESC
LIMIT 1
SQL,
            ['organizationId' => strtolower($organizationId)],
        );

        if ($row === false) {
            return null;
        }

        /** @var array{competition_slug: string, series_slug: null|string, round_slug: string} $row */
        return [
            'competitionSlug' => $row['competition_slug'],
            'seriesSlug' => $row['series_slug'],
            'roundSlug' => $row['round_slug'],
        ];
    }
}
