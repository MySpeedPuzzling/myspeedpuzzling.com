<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ListingRequestItemOverview;
use SpeedPuzzling\Web\Results\ListingRequestOfferOverview;
use SpeedPuzzling\Web\Results\ListingRequestOverview;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\ListingRequestItemStatus;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;

/**
 * Listing requests as their two sides see them (docs/features/marketplace/12-listing-requests.md): "Sent" (the viewer
 * asked; the counterpart is the seller), "Received" (the viewer sells; the counterpart is the buyer) and one request for
 * its page. Only ever the viewer's own requests, one statement each.
 *
 * Whoever the viewer blocks is left out (HiddenPlayers). Who asks is named to the seller even when private - asking was
 * their consent; a private seller the buyer may not see is shown by code. A private counterpart is never shown by their
 * picture.
 *
 * A puzzle a round has hidden since it was asked for is not told to the other side while it is hidden from them
 * (SecretPuzzleAccess); whose listing it is reads it as on their own list (SecretPuzzlesOnLists::sqlOffer()). Of a whole box any of
 * its puzzles hides it, as on the lists.
 */
readonly final class GetListingRequests
{
    private const int LIMIT = 100;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    /**
     * @return list<ListingRequestOverview> newest first
     */
    public function sentBy(string $buyerId): array
    {
        return $this->requests('buyer', 'lr.buyer_id = :viewerId', ['viewerId' => $buyerId]);
    }

    /**
     * @return list<ListingRequestOverview> waiting first, then newest first
     */
    public function receivedBy(string $sellerId): array
    {
        return $this->requests('seller', 'lr.seller_id = :viewerId', ['viewerId' => $sellerId]);
    }

    /**
     * One request for its page - null for anybody but its buyer or seller.
     */
    public function forViewer(string $requestId, string $viewerId): null|ListingRequestOverview
    {
        if (Uuid::isValid($requestId) === false || Uuid::isValid($viewerId) === false) {
            return null;
        }

        $params = ['viewerId' => $viewerId, 'requestId' => $requestId];

        return $this->requests('buyer', 'lr.id = :requestId AND lr.buyer_id = :viewerId', $params)[0]
            ?? $this->requests('seller', 'lr.id = :requestId AND lr.seller_id = :viewerId', $params)[0]
            ?? null;
    }

    /**
     * How many requests wait for the seller's answer - the "Requests (2 waiting)" link on their own sell/swap list.
     */
    public function waitingCountFor(string $sellerId): int
    {
        if (Uuid::isValid($sellerId) === false) {
            return 0;
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('lr.buyer_id');

        $query = <<<SQL
SELECT COUNT(DISTINCT lr.id)
FROM listing_request lr
JOIN listing_request_item item ON item.request_id = lr.id AND item.status = 'waiting'
WHERE lr.seller_id = :sellerId{$notHidden}
SQL;

        $count = $this->database->executeQuery($query, ['sellerId' => $sellerId])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param 'buyer'|'seller' $viewerRole
     * @param array<string, string> $params
     * @return list<ListingRequestOverview>
     */
    private function requests(string $viewerRole, string $condition, array $params): array
    {
        if (Uuid::isValid($params['viewerId']) === false) {
            return [];
        }

        $counterpartColumn = $viewerRole === 'buyer' ? 'lr.seller_id' : 'lr.buyer_id';
        $notHidden = $this->hiddenPlayers->sqlExclude('cp.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('cp');
        // Who asks is named to the seller even when private (asking was their consent)
        $name = $viewerRole === 'buyer' ? "CASE WHEN {$isPrivate} THEN NULL ELSE cp.name END" : 'cp.name';
        // The seller sees what still waits for them first
        $order = $viewerRole === 'seller'
            ? "EXISTS (SELECT 1 FROM listing_request_item w WHERE w.request_id = lr.id AND w.status = 'waiting') DESC, lr.created_at DESC, lr.id DESC"
            : 'lr.created_at DESC, lr.id DESC';
        $limit = self::LIMIT;

        $query = <<<SQL
SELECT
    lr.id AS request_id,
    lr.buyer_id,
    lr.seller_id,
    cp.id AS counterpart_id,
    {$name} AS counterpart_name,
    cp.code AS counterpart_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE cp.avatar END AS counterpart_avatar,
    {$isPrivate} AS counterpart_is_private,
    lr.note,
    lr.created_at,
    lr.expires_at,
    lr.replied_at IS NOT NULL AS replied,
    (
        SELECT json_agg(json_build_object(
            'item_id', item.id,
            'box_name', item.box_name,
            'box_puzzles', (SELECT json_agg(inside.puzzle_id) FROM sell_swap_list_item_box_puzzle inside WHERE inside.listing_id = item.listing_id),
            'puzzle_id', p.id,
            'puzzle_name', p.name,
            'pieces_count', p.pieces_count,
            'manufacturer_name', m.name,
            'image', CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END,
            'status', item.status,
            'listing_type', item.listing_type,
            'price', item.price,
            'currency', item.currency,
            'condition', item.condition,
            'reserved_by_request', item.reserved_by_request,
            'listing_id', ssli.id,
            'current_price', ssli.price,
            'reserved_for_buyer', COALESCE(ssli.reserved AND ssli.reserved_for_player_id = lr.buyer_id, false),
            'reserved_for_somebody_else', COALESCE(ssli.reserved AND (ssli.reserved_for_player_id IS NULL OR ssli.reserved_for_player_id <> lr.buyer_id), false)
        ) ORDER BY COALESCE(item.box_name, p.name), item.id)
        FROM listing_request_item item
        JOIN puzzle p ON p.id = item.puzzle_id
        LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
        LEFT JOIN sell_swap_list_item ssli ON ssli.id = item.listing_id
        WHERE item.request_id = lr.id
    ) AS items,
    (
        SELECT json_agg(json_build_object(
            'box_name', offer.box_name,
            'box_puzzles', (SELECT json_agg(inside.puzzle_id) FROM sell_swap_list_item_box_puzzle inside WHERE inside.listing_id = offer.listing_id),
            'puzzle_id', p.id,
            'puzzle_name', p.name,
            'pieces_count', p.pieces_count,
            'manufacturer_name', m.name,
            'image', CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END,
            'listing_type', offer.listing_type,
            'condition', offer.condition,
            'listing_id', offer.listing_id
        ) ORDER BY COALESCE(offer.box_name, p.name), offer.id)
        FROM listing_request_offer offer
        JOIN puzzle p ON p.id = offer.puzzle_id
        LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
        WHERE offer.request_id = lr.id
    ) AS offers
FROM listing_request lr
JOIN player cp ON cp.id = {$counterpartColumn}
WHERE {$condition}{$notHidden}
ORDER BY {$order}
LIMIT {$limit}
SQL;

        /** @var list<array{request_id: string, buyer_id: string, seller_id: string, counterpart_id: string, counterpart_name: null|string, counterpart_code: string, counterpart_avatar: null|string, counterpart_is_private: bool, note: null|string, created_at: string, expires_at: string, replied: bool, items: null|string, offers: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, [...$params, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        $itemsOf = [];
        $offersOf = [];

        foreach ($rows as $row) {
            /** @var list<array{item_id: string, box_name: null|string, box_puzzles: null|list<string>, puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, status: string, listing_type: string, price: null|float|int, currency: null|string, condition: string, reserved_by_request: bool, listing_id: null|string, current_price: null|float|int, reserved_for_buyer: bool, reserved_for_somebody_else: bool}> $items */
            $items = $row['items'] !== null ? json_decode($row['items'], true, flags: JSON_THROW_ON_ERROR) : [];
            $itemsOf[$row['request_id']] = $items;
            /** @var list<array{box_name: null|string, box_puzzles: null|list<string>, puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, listing_type: string, condition: string, listing_id: null|string}> $offers */
            $offers = $row['offers'] !== null ? json_decode($row['offers'], true, flags: JSON_THROW_ON_ERROR) : [];
            $offersOf[$row['request_id']] = $offers;
        }

        // The other side's listings: the seller's for the buyer, what the buyer offers in exchange for the seller. One statement
        // for all of the page
        $theirs = array_merge(...array_map(self::puzzlesOf(...), array_merge(...array_values($viewerRole === 'buyer' ? $itemsOf : $offersOf))));
        $secret = $theirs === [] ? [] : $this->secretPuzzleAccess->hiddenFromPlayerAmong($theirs, $params['viewerId']);
        $secretItems = $viewerRole === 'buyer' ? $secret : [];
        $secretOffers = $viewerRole === 'seller' ? $secret : [];

        $listingsOfBoxes = [];

        foreach ([...array_merge(...array_values($itemsOf)), ...array_merge(...array_values($offersOf))] as $listing) {
            if ($listing['box_name'] !== null) {
                $listingsOfBoxes[] = $listing['listing_id'];
            }
        }

        $boxes = $this->getOfferedBoxes->ofOffers($listingsOfBoxes);

        return array_map(static function (array $row) use ($itemsOf, $offersOf, $secretItems, $secretOffers, $boxes): ListingRequestOverview {
            // They stand by name: the hidden ones go last, the place would tell something
            $items = self::hiddenLast($itemsOf[$row['request_id']], $secretItems);
            $offers = self::hiddenLast($offersOf[$row['request_id']], $secretOffers);

            return new ListingRequestOverview(
                requestId: $row['request_id'],
                buyerId: $row['buyer_id'],
                sellerId: $row['seller_id'],
                counterpartId: $row['counterpart_id'],
                counterpartName: $row['counterpart_name'],
                counterpartCode: $row['counterpart_code'],
                counterpartAvatar: $row['counterpart_avatar'],
                counterpartIsPrivate: $row['counterpart_is_private'],
                note: $row['note'],
                createdAt: new DateTimeImmutable($row['created_at']),
                expiresAt: new DateTimeImmutable($row['expires_at']),
                replied: $row['replied'],
                items: array_map(static function (array $item) use ($secretItems, $boxes): ListingRequestItemOverview {
                    $isSecret = self::isSecret($item, $secretItems);
                    $box = $isSecret ? null : self::boxOf($item, $boxes);
                    $showsPuzzle = $isSecret === false && $box === null;

                    return new ListingRequestItemOverview(
                        itemId: $item['item_id'],
                        puzzleId: $showsPuzzle ? $item['puzzle_id'] : null,
                        puzzleName: $showsPuzzle ? $item['puzzle_name'] : $box?->name,
                        piecesCount: $showsPuzzle ? $item['pieces_count'] : null,
                        manufacturerName: $showsPuzzle ? $item['manufacturer_name'] : null,
                        image: $showsPuzzle ? $item['image'] : null,
                        status: ListingRequestItemStatus::from($item['status']),
                        listingType: ListingType::from($item['listing_type']),
                        price: $item['price'] !== null ? (float) $item['price'] : null,
                        currency: $item['currency'],
                        condition: PuzzleCondition::from($item['condition']),
                        reservedByRequest: $item['reserved_by_request'],
                        listingId: $item['listing_id'],
                        currentPrice: $item['current_price'] !== null ? (float) $item['current_price'] : null,
                        reservedForBuyer: $item['reserved_for_buyer'],
                        reservedForSomebodyElse: $item['reserved_for_somebody_else'],
                        box: $box,
                    );
                }, $items),
                offers: array_map(static function (array $offer) use ($secretOffers, $boxes): ListingRequestOfferOverview {
                    $isSecret = self::isSecret($offer, $secretOffers);
                    $box = $isSecret ? null : self::boxOf($offer, $boxes);
                    $showsPuzzle = $isSecret === false && $box === null;

                    return new ListingRequestOfferOverview(
                        puzzleId: $showsPuzzle ? $offer['puzzle_id'] : null,
                        puzzleName: $showsPuzzle ? $offer['puzzle_name'] : $box?->name,
                        piecesCount: $showsPuzzle ? $offer['pieces_count'] : null,
                        manufacturerName: $showsPuzzle ? $offer['manufacturer_name'] : null,
                        image: $showsPuzzle ? $offer['image'] : null,
                        listingType: ListingType::from($offer['listing_type']),
                        condition: PuzzleCondition::from($offer['condition']),
                        listingId: $offer['listing_id'],
                        box: $box,
                    );
                }, $offers),
            );
        }, $rows);
    }

    /**
     * @param array{puzzle_id: string, box_puzzles: null|list<string>, ...} $listing
     * @return list<string>
     */
    private static function puzzlesOf(array $listing): array
    {
        return [$listing['puzzle_id'], ...$listing['box_puzzles'] ?? []];
    }

    /**
     * @param array{puzzle_id: string, box_puzzles: null|list<string>, ...} $listing
     * @param array<string, true> $secret
     */
    private static function isSecret(array $listing, array $secret): bool
    {
        return array_any(self::puzzlesOf($listing), static fn (string $puzzleId): bool => isset($secret[$puzzleId]));
    }

    /**
     * What is known of the box asked for: its name alone once the listing is gone
     *
     * @param array{box_name: null|string, listing_id: null|string, ...} $listing
     * @param array<string, OfferedBox> $boxes
     */
    private static function boxOf(array $listing, array $boxes): null|OfferedBox
    {
        return $listing['box_name'] === null ? null : $boxes[$listing['listing_id'] ?? ''] ?? new OfferedBox($listing['box_name'], []);
    }

    /**
     * @template T of array{puzzle_id: string, box_puzzles: null|list<string>, ...}
     * @param list<T> $listings
     * @param array<string, true> $secret
     * @return list<T>
     */
    private static function hiddenLast(array $listings, array $secret): array
    {
        return [
            ...array_filter($listings, static fn (array $listing): bool => self::isSecret($listing, $secret) === false),
            ...array_filter($listings, static fn (array $listing): bool => self::isSecret($listing, $secret)),
        ];
    }
}
