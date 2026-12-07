<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Edit profile's "Show all N older photos to others" (docs/features/result-photos.md §1): the player's own photos no
 * decision covers yet - results they added (tracker) with a cover and no `result_media` row, the cover and photos 2-5
 * counted. The same results ShowOlderResultPhotosToOthersHandler switches on. The player's own data, nobody else's.
 */
readonly final class GetOlderPrivateResultPhotos
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function countFor(string $playerId): int
    {
        $count = $this->database->fetchOne(<<<SQL
SELECT COALESCE(SUM(1 + (SELECT COUNT(*) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id)), 0)
FROM puzzle_solving_time pst
WHERE pst.player_id = :playerId
  AND pst.finished_puzzle_photo IS NOT NULL
  AND pst.created_via IS DISTINCT FROM 'event_import'
  AND NOT EXISTS (SELECT 1 FROM result_media rm WHERE rm.puzzle_solving_time_id = pst.id)
SQL, ['playerId' => $playerId]);

        return is_numeric($count) ? (int) $count : 0;
    }
}
