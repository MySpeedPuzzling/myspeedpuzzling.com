<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PreviouslyOwned\PreviouslyOwnedRow;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * The player's own "Previously owned" entries (docs/features/collections/home-collection/README.md "Selling and
 * swapping") - for their own My data tab and sheet only: every statement is bound to the player id the caller passes,
 * which is always the signed-in player's (PreviouslyOwnedOfViewer). Never the owner's values (those are
 * GetPreviouslyOwnedPuzzleValues'), never a photo key (a count).
 *
 * The price and the counterparty come from the sold/swapped history row the entry links to, worded as that history
 * shows them (a registered buyer by name or #code, else the name typed). A puzzle whose picture a competition keeps
 * secret shows none.
 *
 * Index: (player_id, left_at) of previously_owned_puzzle; the photo count by `custom_copy_photo_fk_previously_owned`.
 */
readonly final class GetPreviouslyOwnedPuzzles
{
    private const string SELECT = <<<SQL
SELECT
    pop.id AS entry_id,
    pop.how,
    pop.left_at,
    pop.copies,
    pop.comment,
    pop.collection_names,
    pop.owned_since,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS manufacturer_name,
    ssi.price,
    ssi.currency,
    ssi.buyer_name,
    ssi.box_name,
    bp.id AS buyer_player_id,
    bp.name AS buyer_player_name,
    bp.code AS buyer_player_code,
    (SELECT COUNT(*) FROM copy_photo cp WHERE cp.previously_owned_puzzle_id = pop.id) AS photo_count
FROM previously_owned_puzzle pop
JOIN puzzle p ON p.id = pop.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN sold_swapped_item ssi ON ssi.id = pop.sold_swapped_item_id
LEFT JOIN player bp ON bp.id = ssi.buyer_player_id
SQL;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Newest first
     *
     * @return list<PreviouslyOwnedRow>
     */
    public function ofPlayer(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $query = self::SELECT . "\nWHERE pop.player_id = :playerId\nORDER BY pop.left_at DESC, pop.id DESC";

        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        return array_map(self::row(...), $rows);
    }

    /**
     * One entry of the player - null when it is not there or is somebody else's (never told apart)
     */
    public function oneOfPlayer(string $entryId, string $playerId): null|PreviouslyOwnedRow
    {
        if (Uuid::isValid($entryId) === false || Uuid::isValid($playerId) === false) {
            return null;
        }

        $query = self::SELECT . "\nWHERE pop.id = :entryId AND pop.player_id = :playerId";

        $row = $this->database
            ->executeQuery($query, ['entryId' => $entryId, 'playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAssociative();

        return $row === false ? null : self::row($row);
    }

    public function countOfPlayer(string $playerId): int
    {
        if (Uuid::isValid($playerId) === false) {
            return 0;
        }

        $result = $this->database
            ->executeQuery('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :playerId', ['playerId' => $playerId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function row(array $row): PreviouslyOwnedRow
    {
        /** @var array{
         *     entry_id: string,
         *     how: string,
         *     left_at: string,
         *     copies: int|string,
         *     comment: null|string,
         *     collection_names: null|string,
         *     owned_since: null|string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     pieces_count: int|string,
         *     image: null|string,
         *     image_ratio: null|string,
         *     manufacturer_name: null|string,
         *     price: null|string|float,
         *     currency: null|string,
         *     buyer_name: null|string,
         *     box_name: null|string,
         *     buyer_player_id: null|string,
         *     buyer_player_name: null|string,
         *     buyer_player_code: null|string,
         *     photo_count: int|string,
         * } $row
         */
        $names = $row['collection_names'] !== null ? json_decode($row['collection_names'], true) : [];

        return new PreviouslyOwnedRow(
            entryId: $row['entry_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            piecesCount: (int) $row['pieces_count'],
            manufacturerName: $row['manufacturer_name'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            how: HowPuzzleLeft::tryFrom($row['how']) ?? HowPuzzleLeft::Sold,
            leftAt: new DateTimeImmutable($row['left_at']),
            copies: (int) $row['copies'],
            price: $row['price'] !== null ? (float) $row['price'] : null,
            currency: $row['currency'],
            buyerPlayerId: $row['buyer_player_id'],
            buyerPlayerName: $row['buyer_player_name'],
            buyerPlayerCode: $row['buyer_player_code'],
            buyerName: $row['buyer_name'],
            boxName: $row['box_name'],
            photoCount: (int) $row['photo_count'],
            comment: $row['comment'],
            collectionNames: is_array($names) ? array_values(array_filter($names, is_string(...))) : [],
            ownedSince: $row['owned_since'] !== null ? new DateTimeImmutable($row['owned_since']) : null,
        );
    }
}
