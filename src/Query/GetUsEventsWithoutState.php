<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The backfill's candidates (docs/features/us-states.md "Backfill"): every event and series in the US without a state
 * yet - drafts, pending and rejected ones too, the state is a fact of the place.
 */
readonly final class GetUsEventsWithoutState
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{kind: 'competition'|'series', id: string, name: string, location: null|string}>
     */
    public function all(): array
    {
        /** @var list<array{kind: 'competition'|'series', id: string, name: string, location: null|string}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT 'competition' AS kind, c.id, c.name, c.location
FROM competition c
WHERE LOWER(c.location_country_code) = 'us' AND c.location_subdivision_code IS NULL
UNION ALL
SELECT 'series' AS kind, cs.id, cs.name, cs.location
FROM competition_series cs
WHERE LOWER(cs.location_country_code) = 'us' AND cs.location_subdivision_code IS NULL
ORDER BY kind, name, id
SQL)->fetchAllAssociative();

        return $rows;
    }
}
