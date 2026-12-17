<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\Export\ExportableEventPuzzle;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzle;

/**
 * The puzzles the player added to events' collections (docs/features/data-export.md "event_puzzles") - their own data,
 * every one of them: also of a past event, a draft, or a collection that is turned off. Only a puzzle kept secret right
 * now waits for its reveal. One statement.
 */
readonly final class GetExportableEventPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private string $uploadedAssetsBaseUrl,
    ) {
    }

    /**
     * @return list<ExportableEventPuzzle>
     */
    public function byPlayerId(string $playerId): array
    {
        $puzzleColumns = ExportablePuzzle::SQL_COLUMNS;

        /** @var list<array{event_puzzle_id: string, event_id: null|string, event_name: null|string, event_series_id: null|string, event_series_name: null|string, added_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    entry.id AS event_puzzle_id,
    c.id AS event_id,
    c.name AS event_name,
    cs.id AS event_series_id,
    cs.name AS event_series_name,
    entry.added_at,
    {$puzzleColumns}
FROM event_collection_entry entry
INNER JOIN event_collection ec ON ec.id = entry.collection_id
INNER JOIN puzzle p ON p.id = entry.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN competition c ON c.id = ec.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(ec.series_id, c.series_id)
WHERE entry.player_id = :playerId
    AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp)
ORDER BY entry.added_at, entry.id
SQL, [
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(fn (array $row): ExportableEventPuzzle => ExportableEventPuzzle::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl), $rows);
    }
}
