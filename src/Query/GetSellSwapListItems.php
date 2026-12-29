<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Ramsey\Uuid\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzleMarketplaceOffer;
use SpeedPuzzling\Web\Results\PuzzleOffers;
use SpeedPuzzling\Web\Results\SellSwapListItemOverview;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetSellSwapListItems
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @return array<SellSwapListItemOverview>
     */
    public function byPlayerId(string $playerId): array
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'ssli.puzzle_id');
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $query = <<<SQL
SELECT
    ssli.id as sell_swap_list_item_id,
    ssli.listing_type,
    ssli.price,
    ssli.condition,
    ssli.comment,
    ssli.added_at,
    ssli.reserved,
    ssli.reserved_for_player_id,
    COALESCE(rp.name, '#' || UPPER(rp.code)) as reserved_for_player_name,
    ssli.published_on_marketplace,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    (SELECT COALESCE(json_agg(lp.path ORDER BY lp.position, lp.id), '[]') FROM sell_swap_list_item_photo lp WHERE lp.listing_id = ssli.id AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now::timestamp)) AS photo_paths
FROM sell_swap_list_item ssli
JOIN puzzle p ON ssli.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player rp ON ssli.reserved_for_player_id = rp.id
WHERE ssli.player_id = :playerId{$shown}
ORDER BY ssli.added_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'playerId' => $playerId])
            ->fetchAllAssociative();

        return array_map(static function (array $row): SellSwapListItemOverview {
            /** @var array{
             *     sell_swap_list_item_id: string,
             *     listing_type: string,
             *     price: string|null,
             *     condition: string,
             *     comment: string|null,
             *     added_at: string,
             *     reserved: bool,
             *     reserved_for_player_id: string|null,
             *     reserved_for_player_name: string|null,
             *     published_on_marketplace: bool,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     search_names: null|string,
             *     search_codes: null|string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     photo_paths: string,
             * } $row
             */

            return new SellSwapListItemOverview(
                sellSwapListItemId: $row['sell_swap_list_item_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                searchNames: $row['search_names'],
                searchCodes: $row['search_codes'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                listingType: ListingType::from($row['listing_type']),
                price: $row['price'] !== null ? (float) $row['price'] : null,
                condition: PuzzleCondition::from($row['condition']),
                comment: $row['comment'],
                addedAt: new DateTimeImmutable($row['added_at']),
                reserved: (bool) $row['reserved'],
                reservedForPlayerId: $row['reserved_for_player_id'],
                reservedForPlayerName: $row['reserved_for_player_name'],
                publishedOnMarketplace: (bool) $row['published_on_marketplace'],
                photoPaths: self::photoPaths($row['photo_paths']),
            );
        }, $data);
    }

    public function byItemId(string $itemId): SellSwapListItemOverview
    {
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $query = <<<SQL
SELECT
    ssli.id as sell_swap_list_item_id,
    ssli.listing_type,
    ssli.price,
    ssli.condition,
    ssli.comment,
    ssli.added_at,
    ssli.reserved,
    ssli.reserved_for_player_id,
    COALESCE(rp.name, '#' || UPPER(rp.code)) as reserved_for_player_name,
    ssli.published_on_marketplace,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    (SELECT COALESCE(json_agg(lp.path ORDER BY lp.position, lp.id), '[]') FROM sell_swap_list_item_photo lp WHERE lp.listing_id = ssli.id AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now::timestamp)) AS photo_paths
FROM sell_swap_list_item ssli
JOIN puzzle p ON ssli.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player rp ON ssli.reserved_for_player_id = rp.id
WHERE ssli.id = :itemId
SQL;

        $row = $this->database
            ->executeQuery($query, ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'itemId' => $itemId])
            ->fetchAssociative();

        if ($row === false) {
            throw new \SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound();
        }

        /** @var array{
         *     sell_swap_list_item_id: string,
         *     listing_type: string,
         *     price: string|null,
         *     condition: string,
         *     comment: string|null,
         *     added_at: string,
         *     reserved: bool,
         *     reserved_for_player_id: string|null,
         *     reserved_for_player_name: string|null,
         *     published_on_marketplace: bool,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     search_names: null|string,
         *     search_codes: null|string,
         *     pieces_count: int,
         *     image: string|null,
         *     image_ratio: string|null,
         *     manufacturer_name: string|null,
         *     photo_paths: string,
         * } $row
         */

        return new SellSwapListItemOverview(
            sellSwapListItemId: $row['sell_swap_list_item_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
            searchNames: $row['search_names'],
            searchCodes: $row['search_codes'],
            piecesCount: $row['pieces_count'],
            manufacturerName: $row['manufacturer_name'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            listingType: ListingType::from($row['listing_type']),
            price: $row['price'] !== null ? (float) $row['price'] : null,
            condition: PuzzleCondition::from($row['condition']),
            comment: $row['comment'],
            addedAt: new DateTimeImmutable($row['added_at']),
            reserved: (bool) $row['reserved'],
            reservedForPlayerId: $row['reserved_for_player_id'],
            reservedForPlayerName: $row['reserved_for_player_name'],
            publishedOnMarketplace: (bool) $row['published_on_marketplace'],
            photoPaths: self::photoPaths($row['photo_paths']),
        );
    }

    public function countByPlayerId(string $playerId): int
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'sell_swap_list_item.puzzle_id');
        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM sell_swap_list_item
WHERE player_id = :playerId{$shown}
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * The id of the player's listing of a puzzle (one per player and puzzle), null when there is none
     */
    public function listingIdOf(string $playerId, string $puzzleId): null|string
    {
        $result = $this->database
            ->executeQuery(
                'SELECT id FROM sell_swap_list_item WHERE player_id = :playerId AND puzzle_id = :puzzleId',
                ['playerId' => $playerId, 'puzzleId' => $puzzleId],
            )
            ->fetchOne();

        return is_string($result) ? $result : null;
    }

    /**
     * Whether any of these puzzles is listed by the player as "Sell or swap" - the bulk "Mark as sold/swapped" asks
     * how those left only then
     *
     * @param list<string> $puzzleIds
     */
    public function hasSellOrSwapAmong(string $playerId, array $puzzleIds): bool
    {
        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($puzzleIds === []) {
            return false;
        }

        $query = <<<SQL
SELECT EXISTS (
    SELECT 1 FROM sell_swap_list_item
    WHERE player_id = :playerId AND puzzle_id IN (:puzzleIds) AND listing_type = :both
)
SQL;

        return (bool) $this->database
            ->executeQuery(
                $query,
                ['playerId' => $playerId, 'puzzleIds' => $puzzleIds, 'both' => ListingType::Both->value],
                ['puzzleIds' => ArrayParameterType::STRING],
            )
            ->fetchOne();
    }

    public function isPuzzleInSellSwapList(string $playerId, string $puzzleId): bool
    {
        $query = <<<SQL
SELECT COUNT(*) as count
FROM sell_swap_list_item
WHERE player_id = :playerId AND puzzle_id = :puzzleId
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    /**
     * @param string[] $puzzleIds
     * @return array<string, int> puzzleId => count
     */
    public function countByPuzzleIds(array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $query = <<<SQL
SELECT puzzle_id, COUNT(*) as offer_count
FROM sell_swap_list_item
WHERE puzzle_id IN (:puzzleIds)
AND published_on_marketplace = true
GROUP BY puzzle_id
SQL;

        $data = $this->database
            ->executeQuery($query, ['puzzleIds' => $puzzleIds], ['puzzleIds' => ArrayParameterType::STRING])
            ->fetchAllAssociative();

        $counts = [];
        foreach ($data as $row) {
            /** @var array{puzzle_id: string, offer_count: int|string} $row */
            $counts[$row['puzzle_id']] = (int) $row['offer_count'];
        }

        return $counts;
    }

    /**
     * Offers usable in schema.org Product structured data: published, not reserved,
     * with a price and a seller currency that is a standard ISO 4217 code.
     *
     * @return array<PuzzleMarketplaceOffer>
     */
    public function marketplaceOffersByPuzzleId(string $puzzleId): array
    {
        $notHidden = $this->hiddenPlayers->sqlExclude('player.id') . $this->secretPuzzlesOnLists->sqlOffer('ssli');

        $query = <<<SQL
SELECT ssli.price, ssli.condition, player.sell_swap_list_settings->>'currency' AS currency
FROM sell_swap_list_item ssli
JOIN player ON ssli.player_id = player.id
WHERE ssli.puzzle_id = :puzzleId
AND ssli.published_on_marketplace = true
AND ssli.reserved = false
AND ssli.price > 0
AND player.sell_swap_list_settings->>'currency' IN ('USD', 'EUR', 'GBP', 'CZK', 'PLN')
{$notHidden}
ORDER BY ssli.price
SQL;

        $data = $this->database
            ->executeQuery($query, ['puzzleId' => $puzzleId])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleMarketplaceOffer {
            /** @var array{price: string|float, condition: string, currency: string} $row */

            return new PuzzleMarketplaceOffer(
                price: (float) $row['price'],
                currency: $row['currency'],
                condition: PuzzleCondition::from($row['condition']),
            );
        }, $data);
    }

    /**
     * How many offers of the puzzle the viewer finds behind the link the number stands on: without those of a seller they
     * blocked, as on the marketplace itself
     */
    public function countByPuzzleId(string $puzzleId): int
    {
        $notHidden = $this->hiddenPlayers->sqlExclude('sell_swap_list_item.player_id') . $this->secretPuzzlesOnLists->sqlOffer('sell_swap_list_item');

        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM sell_swap_list_item
WHERE puzzle_id = :puzzleId
AND published_on_marketplace = true
{$notHidden}
SQL;

        $result = $this->database
            ->executeQuery($query, ['puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    public function offersOfPuzzle(string $puzzleId): null|PuzzleOffers
    {
        $shown = $this->secretPuzzlesOnLists->sqlOffer('sell_swap_list_item');

        $query = <<<SQL
SELECT puzzle.name AS puzzle_name, COUNT(sell_swap_list_item.id) AS offer_count
FROM puzzle
LEFT JOIN sell_swap_list_item ON sell_swap_list_item.puzzle_id = puzzle.id AND sell_swap_list_item.published_on_marketplace = true{$shown}
WHERE puzzle.id = :puzzleId
GROUP BY puzzle.id
SQL;

        /** @var false|array{puzzle_name: string, offer_count: int|string} $row */
        $row = $this->database
            ->executeQuery($query, ['puzzleId' => $puzzleId])
            ->fetchAssociative();

        return $row === false ? null : new PuzzleOffers($row['puzzle_name'], (int) $row['offer_count']);
    }

    /**
     * The public keys of the photos shown on a listing (docs/features/collections/home-collection/README.md "On a
     * listing") - copies the seller published, never a `private/` key
     *
     * @return list<string>
     */
    private static function photoPaths(string $json): array
    {
        $paths = json_decode($json, true);

        return is_array($paths) ? array_values(array_filter($paths, is_string(...))) : [];
    }
}
