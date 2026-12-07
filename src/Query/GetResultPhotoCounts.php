<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;

/**
 * The camera on the puzzle page's leaderboard rows (docs/features/result-photos.md "As built: phase 3"): how many photos
 * of each result the viewer would see on its result detail - whoever may edit it all of them, everybody else those shown
 * to others (ResultPhotosVisibility::sqlVisibleToViewer()).
 *
 * Asked for the rows the table shows that have a cover (`hasCover` of the leaderboard rows) - by primary key, one
 * statement, none when no shown row has a cover. Kept out of the leaderboard statements on purpose: there the visibility
 * subqueries were costed for every result of the puzzle (measured on a copy of the data: the largest puzzle's three
 * statements +15 ms, and twice that once the cost passed Postgres' JIT threshold).
 *
 * Who is on the leaderboard (blocked, private, suspicious, imported) the leaderboard statements already decided: this
 * only counts photos of rows they returned.
 */
readonly final class GetResultPhotoCounts
{
    public function __construct(
        private Connection $database,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $timeIds
     * @return array<string, int> time id => photos (only results with a photo the viewer sees)
     */
    public function visibleTo(array $timeIds): array
    {
        $timeIds = array_values(array_unique(array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id))));

        if ($timeIds === []) {
            return [];
        }

        $visible = $this->resultPhotosVisibility->sqlVisibleToViewer('pst', 'puzzle');

        $query = <<<SQL
SELECT
    pst.id,
    1 + (SELECT COUNT(*) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id) AS photos_count
FROM puzzle_solving_time pst
JOIN puzzle ON puzzle.id = pst.puzzle_id
WHERE pst.id IN (:timeIds)
    AND pst.finished_puzzle_photo IS NOT NULL
    AND {$visible}
SQL;

        /** @var array<string, int|string> $counts */
        $counts = $this->database->fetchAllKeyValue($query, [
            'timeIds' => $timeIds,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'timeIds' => ArrayParameterType::STRING,
        ]);

        return array_map(static fn (int|string $count): int => (int) $count, $counts);
    }
}
