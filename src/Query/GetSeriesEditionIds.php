<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The editions of a series in person: EditCompetitionSeries takes their locks when it makes the series an online one.
 */
readonly final class GetSeriesEditionIds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string> none for a series that is online already: nothing changes for its editions
     */
    public function ofInPerson(string $seriesId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT c.id
FROM competition c
INNER JOIN competition_series cs ON cs.id = c.series_id
WHERE cs.id = :seriesId AND cs.is_online = false
ORDER BY c.id
SQL,
            ['seriesId' => $seriesId],
        );

        return $ids;
    }
}
