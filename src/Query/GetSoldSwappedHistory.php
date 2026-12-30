<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\HistoryPerson;
use SpeedPuzzling\Web\Results\SoldSwappedItemOverview;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\ListingType;

readonly final class GetSoldSwappedHistory
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
        private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    /**
     * @return array<SoldSwappedItemOverview>
     */
    public function byPlayerId(string $playerId): array
    {
        $buyerIsPrivate = $this->privateProfileAccess->sqlIsPrivate('bp');
        $query = <<<SQL
SELECT
    ssi.id as sold_swapped_item_id,
    ssi.listing_type,
    ssi.price,
    ssi.currency,
    ssi.buyer_name,
    ssi.sold_at,
    ssi.box_name,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.identification_number as puzzle_identification_number,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    bp.id as buyer_player_id,
    bp.name as buyer_player_name,
    bp.code as buyer_player_code,
    CASE WHEN {$buyerIsPrivate} THEN NULL ELSE bp.country END as buyer_player_country,
    CASE WHEN {$buyerIsPrivate} THEN NULL ELSE bp.avatar END as buyer_player_avatar,
    COALESCE({$buyerIsPrivate}, false) as buyer_player_is_private
FROM sold_swapped_item ssi
JOIN puzzle p ON ssi.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player bp ON ssi.buyer_player_id = bp.id
WHERE ssi.seller_id = :playerId
ORDER BY ssi.sold_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'playerId' => $playerId])
            ->fetchAllAssociative();

        $boxes = $this->getOfferedBoxes->ofSales(array_filter(
            array_column(array_filter($data, static fn (array $row): bool => $row['box_name'] !== null), 'sold_swapped_item_id'),
            is_string(...),
        ));

        return array_map(static function (array $row) use ($boxes): SoldSwappedItemOverview {
            /** @var array{
             *     sold_swapped_item_id: string,
             *     listing_type: string,
             *     price: string|null,
             *     currency: string|null,
             *     buyer_name: string|null,
             *     sold_at: string,
             *     box_name: string|null,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_identification_number: string|null,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     buyer_player_id: string|null,
             *     buyer_player_name: string|null,
             *     buyer_player_code: string|null,
             *     buyer_player_country: string|null,
             *     buyer_player_avatar: string|null,
             *     buyer_player_is_private: bool,
             * } $row
             */

            $box = $boxes[$row['sold_swapped_item_id']] ?? null;

            return new SoldSwappedItemOverview(
                soldSwappedItemId: $row['sold_swapped_item_id'],
                puzzleId: $box === null ? $row['puzzle_id'] : null,
                puzzleName: $box->name ?? $row['puzzle_name'],
                puzzleIdentificationNumber: $box === null ? $row['puzzle_identification_number'] : null,
                piecesCount: $box === null ? $row['pieces_count'] : null,
                manufacturerName: $box === null ? $row['manufacturer_name'] : null,
                image: $box === null ? $row['image'] : null,
                imageRatio: $box === null && $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                listingType: ListingType::from($row['listing_type']),
                price: $row['price'] !== null ? (float) $row['price'] : null,
                currency: $row['currency'],
                buyer: HistoryPerson::of(
                    playerId: $row['buyer_player_id'],
                    playerName: $row['buyer_player_name'],
                    playerCode: $row['buyer_player_code'],
                    playerCountry: $row['buyer_player_country'],
                    playerAvatar: $row['buyer_player_avatar'],
                    isPrivate: $row['buyer_player_is_private'],
                    typedName: $row['buyer_name'] !== '' ? $row['buyer_name'] : null,
                ),
                soldAt: new DateTimeImmutable($row['sold_at']),
                box: $box,
            );
        }, $data);
    }

    public function countByPlayerId(string $playerId): int
    {
        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM sold_swapped_item
WHERE seller_id = :playerId
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }
}
