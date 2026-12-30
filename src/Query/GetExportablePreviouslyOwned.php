<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\Export\ExportablePreviouslyOwned;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzle;

/**
 * The player's "Previously owned" entries for their own library export (docs/features/data-export.md) - one statement.
 * Selects nothing of the owner's values (OwnCustomValuesInExport adds them) and no photo key (a count).
 */
readonly final class GetExportablePreviouslyOwned
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private string $uploadedAssetsBaseUrl,
        private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    /**
     * @return list<ExportablePreviouslyOwned>
     */
    public function byPlayerId(string $playerId): array
    {
        $puzzleColumns = ExportablePuzzle::SQL_COLUMNS;

        $query = <<<SQL
SELECT
    pop.id AS previously_owned_id,
    pop.left_at,
    pop.how,
    pop.copies,
    pop.comment,
    pop.collection_names,
    pop.owned_since,
    pop.sold_swapped_item_id,
    ssi.price,
    ssi.currency,
    COALESCE(buyer.name, '#' || UPPER(buyer.code), ssi.buyer_name) AS buyer_name,
    UPPER(buyer.code) AS buyer_code,
    buyer.id IS NOT NULL AS buyer_registered,
    (SELECT COUNT(*) FROM copy_photo cp WHERE cp.previously_owned_puzzle_id = pop.id) AS photos,
    ssi.box_name,
    {$puzzleColumns}
FROM previously_owned_puzzle pop
INNER JOIN puzzle p ON p.id = pop.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN sold_swapped_item ssi ON ssi.id = pop.sold_swapped_item_id
LEFT JOIN player buyer ON buyer.id = ssi.buyer_player_id
WHERE pop.player_id = :playerId
ORDER BY pop.left_at DESC, pop.id
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        $boxes = $this->getOfferedBoxes->ofSales(array_filter(
            array_column(array_filter($rows, static fn (array $row): bool => $row['box_name'] !== null), 'sold_swapped_item_id'),
            is_string(...),
        ));

        return array_map(
            fn (array $row): ExportablePreviouslyOwned => ExportablePreviouslyOwned::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl, $boxes),
            $rows,
        );
    }
}
