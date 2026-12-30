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
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;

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
        $shown = $this->secretPuzzlesOnLists->sqlOnSellSwapListOf($playerId, 'ssli');
        $searchKeys = $this->searchKeys();
        $noPictureInBoxHidden = $this->secretPuzzlesOnLists->sqlNoPictureInBoxHidden('ssli.id');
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
    ssli.box_name,
    {$searchKeys},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    (SELECT COALESCE(json_agg(lp.path ORDER BY lp.position, lp.id), '[]') FROM sell_swap_list_item_photo lp WHERE lp.listing_id = ssli.id AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now::timestamp){$noPictureInBoxHidden}) AS photo_paths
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
             *     box_name: null|string,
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
                searchNames: self::withBoxName($row['search_names'], $row['box_name']),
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
        $searchKeys = $this->searchKeys();
        $noPictureInBoxHidden = $this->secretPuzzlesOnLists->sqlNoPictureInBoxHidden('ssli.id');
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
    ssli.box_name,
    {$searchKeys},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    (SELECT COALESCE(json_agg(lp.path ORDER BY lp.position, lp.id), '[]') FROM sell_swap_list_item_photo lp WHERE lp.listing_id = ssli.id AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now::timestamp){$noPictureInBoxHidden}) AS photo_paths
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
         *     box_name: null|string,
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
            searchNames: self::withBoxName($row['search_names'], $row['box_name']),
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
        $shown = $this->secretPuzzlesOnLists->sqlOnSellSwapListOf($playerId, 'sell_swap_list_item');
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
     * The id of the player's listing of a puzzle, null when there is none. The one of the puzzle alone (one per player and
     * puzzle) before one of a box it is in.
     */
    public function listingIdOf(string $playerId, string $puzzleId): null|string
    {
        $pairs = OfferedPuzzle::pairs();
        $query = <<<SQL
SELECT ssli.id
FROM sell_swap_list_item ssli
JOIN {$pairs} offered ON offered.listing_id = ssli.id
WHERE ssli.player_id = :playerId AND offered.puzzle_id = :puzzleId
ORDER BY offered.of_box, ssli.added_at, ssli.id
LIMIT 1
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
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

        $pairs = OfferedPuzzle::pairs();
        $query = <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM sell_swap_list_item ssli
    JOIN {$pairs} offered ON offered.listing_id = ssli.id
    WHERE ssli.player_id = :playerId AND offered.puzzle_id IN (:puzzleIds) AND ssli.listing_type = :both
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
        return $this->listingIdOf($playerId, $puzzleId) !== null;
    }

    /**
     * Numbers kept for everybody (PopularPuzzles): an offer that is its seller's alone is in none of them
     *
     * @param string[] $puzzleIds
     * @return array<string, int> puzzleId => count
     */
    public function countByPuzzleIds(array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $pairs = OfferedPuzzle::pairs();
        $shown = $this->secretPuzzlesOnLists->sqlOfferForAnybody('ssli') . $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $query = <<<SQL
SELECT offered.puzzle_id, COUNT(*) as offer_count
FROM {$pairs} offered
JOIN sell_swap_list_item ssli ON ssli.id = offered.listing_id
WHERE offered.puzzle_id IN (:puzzleIds)
AND ssli.published_on_marketplace = true{$shown}
GROUP BY offered.puzzle_id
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
     * with a price and a seller currency that is a standard ISO 4217 code. Never an offer of a whole box: its price is not
     * the price of this puzzle.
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
AND ssli.box_name IS NULL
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
        $notHidden = $this->hiddenPlayers->sqlExclude('ssli.player_id') . $this->secretPuzzlesOnLists->sqlOffer('ssli') . $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $pairs = OfferedPuzzle::pairs();

        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM {$pairs} offered
JOIN sell_swap_list_item ssli ON ssli.id = offered.listing_id
WHERE offered.puzzle_id = :puzzleId
AND ssli.published_on_marketplace = true
{$notHidden}
SQL;

        $result = $this->database
            ->executeQuery($query, ['puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    public function offersOfPuzzle(string $puzzleId): null|PuzzleOffers
    {
        $shown = $this->secretPuzzlesOnLists->sqlOffer('ssli') . $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $pairs = OfferedPuzzle::pairs();

        $query = <<<SQL
SELECT puzzle.name AS puzzle_name, (
    SELECT COUNT(*)
    FROM {$pairs} offered
    JOIN sell_swap_list_item ssli ON ssli.id = offered.listing_id
    WHERE offered.puzzle_id = puzzle.id AND ssli.published_on_marketplace = true{$shown}
) AS offer_count
FROM puzzle
WHERE puzzle.id = :puzzleId
SQL;

        /** @var false|array{puzzle_name: string, offer_count: int|string} $row */
        $row = $this->database
            ->executeQuery($query, ['puzzleId' => $puzzleId])
            ->fetchAssociative();

        return $row === false ? null : new PuzzleOffers($row['puzzle_name'], (int) $row['offer_count']);
    }

    /**
     * Whether the offer is its seller's alone for now: one of its puzzles is hidden. For the page of one offer
     */
    public function isItsSellersAlone(string $itemId): bool
    {
        $shown = $this->secretPuzzlesOnLists->sqlOfferForAnybody('ssli');

        return $this->database
            ->executeQuery("SELECT 1 FROM sell_swap_list_item ssli WHERE ssli.id = :itemId{$shown}", ['itemId' => $itemId])
            ->fetchOne() === false;
    }

    /**
     * What the search field of the list finds an offer by: the names and codes of its puzzle, of a box all its puzzles' -
     * never of one that is hidden or whose picture is (SecretPuzzlesOnLists::sqlFoundBy()). withBoxName() adds the box's
     */
    private function searchKeys(): string
    {
        $hidden = PuzzleArtists::sqlHidden('p');
        $pairs = OfferedPuzzle::pairs();
        $found = $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $ofBox = static fn (string $key): string => <<<SQL
(
        SELECT string_agg(in_box.{$key}, '' ORDER BY in_box.id)
        FROM {$pairs} offered
        JOIN puzzle in_box ON in_box.id = offered.puzzle_id
        WHERE offered.listing_id = ssli.id{$found}
    )
SQL;

        return <<<SQL
CASE WHEN ssli.box_name IS NULL THEN p.search_names ELSE {$ofBox('search_names')} END AS search_names,
    CASE WHEN ssli.box_name IS NOT NULL THEN {$ofBox('search_codes')} WHEN {$hidden} THEN NULL ELSE p.search_codes END AS search_codes
SQL;
    }

    private static function withBoxName(null|string $searchNames, null|string $boxName): null|string
    {
        return $boxName === null ? $searchNames : $searchNames . PuzzleSearchKeys::boxNames($boxName, new PuzzleNames());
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
