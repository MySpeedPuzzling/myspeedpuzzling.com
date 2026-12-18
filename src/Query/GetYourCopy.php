<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\YourCopy;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * The "Your copy" sheet's facts of one collection item of the signed-in player (docs/features/collections/
 * home-collection/README.md "Your copy"): the puzzle (its picture hidden while a competition keeps it secret), the
 * collection and who can see it, the player's other collections that hold the puzzle, and whom it is lent to - one
 * statement. Own data: the caller passes the signed-in player's id, an item of anybody else is null.
 *
 * The item's columns are named one by one - the owner's own values are never read here.
 */
readonly final class GetYourCopy
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function ofOwnItem(string $itemId, string $playerId): null|YourCopy
    {
        if (Uuid::isValid($itemId) === false || Uuid::isValid($playerId) === false) {
            return null;
        }

        // Finished on another list = not on it any more
        $otherIsOpen = OpenCollectionItem::joinedCondition('other', 'other_collection');

        $query = <<<SQL
SELECT
    ci.id AS item_id,
    ci.collection_id,
    c.name AS collection_name,
    c.type AS collection_type,
    c.organization_id IS NOT NULL AS collection_of_organization,
    COALESCE(c.visibility, owner.puzzle_collection_visibility) AS visibility,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.alternative_names AS puzzle_alternative_names,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS brand_name,
    (
        SELECT COALESCE(json_agg(other_collection.name ORDER BY other.collection_id IS NOT NULL, other_collection.name), '[]')
        FROM collection_item other
        LEFT JOIN collection other_collection ON other_collection.id = other.collection_id
        WHERE other.player_id = ci.player_id
            AND other.puzzle_id = ci.puzzle_id
            AND other.id <> ci.id
            AND {$otherIsOpen}
    ) AS also_in,
    lp.id IS NOT NULL AS lent_out,
    holder.name AS holder_name,
    holder.code AS holder_code,
    lp.current_holder_name AS holder_typed_name
FROM collection_item ci
INNER JOIN player owner ON owner.id = ci.player_id
INNER JOIN puzzle p ON p.id = ci.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN collection c ON c.id = ci.collection_id
LEFT JOIN lent_puzzle lp ON lp.owner_player_id = ci.player_id AND lp.puzzle_id = ci.puzzle_id
LEFT JOIN player holder ON holder.id = lp.current_holder_player_id
WHERE ci.id = :itemId
    AND ci.player_id = :playerId
SQL;

        /**
         * @var false|array{
         *     item_id: string,
         *     collection_id: null|string,
         *     collection_name: null|string,
         *     collection_type: null|string,
         *     collection_of_organization: bool,
         *     visibility: string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     pieces_count: int,
         *     image: null|string,
         *     image_ratio: null|string|float,
         *     brand_name: null|string,
         *     also_in: string,
         *     lent_out: bool,
         *     holder_name: null|string,
         *     holder_code: null|string,
         *     holder_typed_name: null|string,
         * } $row
         */
        $row = $this->database->executeQuery($query, [
            'itemId' => $itemId,
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAssociative();

        if ($row === false) {
            return null;
        }

        /** @var list<null|string> $alsoIn */
        $alsoIn = json_decode($row['also_in'], true);
        $typedName = $row['holder_typed_name'] !== null && trim($row['holder_typed_name']) !== '' ? $row['holder_typed_name'] : null;

        return new YourCopy(
            itemId: $row['item_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
            brandName: $row['brand_name'],
            piecesCount: $row['pieces_count'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            collectionId: $row['collection_id'],
            collectionName: $row['collection_name'],
            collectionType: $row['collection_type'] !== null ? CollectionType::from($row['collection_type']) : null,
            collectionOfOrganization: $row['collection_of_organization'],
            collectionVisibility: CollectionVisibility::tryFrom($row['visibility']) ?? CollectionVisibility::Private,
            alsoIn: $alsoIn,
            lentOut: $row['lent_out'],
            lentTo: $row['lent_out'] ? (PlayerDisplayName::orNull($row['holder_name'], $row['holder_code']) ?? $typedName) : null,
        );
    }
}
