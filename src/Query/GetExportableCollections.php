<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Export\ExportableCollection;
use SpeedPuzzling\Web\Value\CollectionOrder;

/**
 * The player's custom collections, private included - own data, exported whether or not the membership that
 * created them is still active (docs/features/data-export.md). The system collection has no row; item counts
 * come from the exported items.
 */
readonly final class GetExportableCollections
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ExportableCollection>
     */
    public function byPlayerId(string $playerId): array
    {
        $order = CollectionOrder::sql('c', 'owner');
        $beforeMain = CollectionOrder::sqlBeforeMain('c', 'owner');

        $query = <<<SQL
SELECT
    c.id AS collection_id,
    c.name,
    c.description,
    c.visibility,
    c.created_at,
    c.type,
    c.icon,
    c.color,
    {$beforeMain} AS before_main
FROM collection c
JOIN player owner ON owner.id = c.player_id
WHERE c.player_id = :playerId
ORDER BY {$order}
SQL;

        /** @var list<array{collection_id: string, name: string, description: null|string, visibility: string, created_at: string, type: string, icon: null|string, color: null|string, before_main: bool}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchAllAssociative();

        return array_map(ExportableCollection::fromDatabaseRow(...), $rows);
    }
}
