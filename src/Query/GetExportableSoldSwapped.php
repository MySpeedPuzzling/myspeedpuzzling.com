<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\Export\ExportableSoldSwappedItem;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzle;
use SpeedPuzzling\Web\Value\OfferedPuzzle;

/**
 * Everything the player sold or swapped away, with the buyer as the sold history shows them (docs/features/data-export.md).
 */
readonly final class GetExportableSoldSwapped
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private string $uploadedAssetsBaseUrl,
        private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    /**
     * @return list<ExportableSoldSwappedItem>
     */
    public function byPlayerId(string $playerId): array
    {
        $puzzleColumns = ExportablePuzzle::SQL_COLUMNS;
        $describedBy = OfferedPuzzle::sqlDescribedBy('ssi', 'sold_swapped_item_box_puzzle');

        $query = <<<SQL
SELECT
    ssi.id AS sold_swapped_item_id,
    ssi.sold_at,
    ssi.listing_type,
    ssi.price,
    ssi.currency,
    COALESCE(buyer.name, '#' || UPPER(buyer.code), ssi.buyer_name) AS buyer_name,
    UPPER(buyer.code) AS buyer_code,
    buyer.id IS NOT NULL AS buyer_registered,
    ssi.box_name,
    {$puzzleColumns}
FROM sold_swapped_item ssi
LEFT JOIN puzzle p ON p.id = {$describedBy}
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player buyer ON buyer.id = ssi.buyer_player_id
WHERE ssi.seller_id = :playerId
ORDER BY ssi.sold_at DESC, ssi.id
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
            fn (array $row): ExportableSoldSwappedItem => ExportableSoldSwappedItem::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl, $boxes),
            $rows,
        );
    }
}
