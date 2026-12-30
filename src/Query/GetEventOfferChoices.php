<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\EventOfferChoice;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The "What will you bring?" picker (docs/features/marketplace/11-events.md): the seller's published listings with
 * their links in one statement - marked for this event or not, and the other marketplace events (qualifying, the
 * seller still going) each is marked for. History rows of past events never show up.
 */
readonly final class GetEventOfferChoices
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetMarketplaceEvents $getMarketplaceEvents,
        private GetOfferedBoxes $getOfferedBoxes,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @return list<EventOfferChoice>
     */
    public function forPicker(string $playerId, string $competitionId): array
    {
        if (Uuid::isValid($playerId) === false || Uuid::isValid($competitionId) === false) {
            return [];
        }

        $qualifies = GetMarketplaceEvents::SQL_QUALIFIES;
        $going = GetMarketplaceEvents::sqlPlayerGoing('c.id', 'ssli.player_id');
        // A puzzle of this event's rounds shows no picture while a round keeps it back - a secret not revealed yet, or an
        // unboxed round before its results are published (RoundPuzzleReveal::sqlImageHidden(), world-series-rules.md W2-a)
        // (one lateral lookup per listing - RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin())
        $roundKeepsPicture = RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin('p', ':competitionId', 'event_picture');
        $imageHidden = '(p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) OR event_picture.kept IS TRUE';

        $namesOfBox = OfferedPuzzle::sqlSearchKeyOfBox('search_names', 'ssli.id', $this->secretPuzzlesOnLists->sqlFoundBy('offered'));

        $query = <<<SQL
SELECT
    ssli.id AS item_id,
    ssli.listing_type,
    ssli.price,
    ssli.condition,
    ssli.reserved,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    ssli.box_name,
    CASE WHEN ssli.box_name IS NULL THEN p.search_names ELSE {$namesOfBox} END AS search_names,
    p.pieces_count,
    CASE WHEN {$imageHidden} THEN NULL ELSE p.image END AS image,
    CASE WHEN {$imageHidden} THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS manufacturer_name,
    EXISTS (
        SELECT 1
        FROM sell_swap_list_item_event this_event
        WHERE this_event.sell_swap_list_item_id = ssli.id
            AND this_event.competition_id = :competitionId
    ) AS bringing,
    (
        SELECT json_agg(COALESCE(NULLIF(c.shortcut, ''), c.name) ORDER BY c.date_from, c.name)
        FROM sell_swap_list_item_event other_event
        JOIN competition c ON c.id = other_event.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE other_event.sell_swap_list_item_id = ssli.id
            AND other_event.competition_id <> :competitionId
            AND {$qualifies}
            AND {$going}
    ) AS also_at
FROM sell_swap_list_item ssli
JOIN puzzle p ON p.id = ssli.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
{$roundKeepsPicture}
WHERE ssli.player_id = :playerId
    AND ssli.published_on_marketplace = true
ORDER BY ssli.added_at DESC, ssli.id DESC
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'competitionId' => $competitionId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                ...$this->getMarketplaceEvents->todayParameter(),
            ])
            ->fetchAllAssociative();

        $boxes = $this->getOfferedBoxes->ofOffers(array_filter(
            array_column(array_filter($rows, static fn (array $row): bool => $row['box_name'] !== null), 'item_id'),
            is_string(...),
        ), $competitionId);

        return array_map(static function (array $row) use ($boxes): EventOfferChoice {
            /**
             * @var array{
             *     item_id: string,
             *     listing_type: string,
             *     price: null|float|string,
             *     condition: string,
             *     reserved: bool,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     box_name: null|string,
             *     search_names: null|string,
             *     pieces_count: int,
             *     image: null|string,
             *     image_ratio: null|float|string,
             *     manufacturer_name: null|string,
             *     bringing: bool,
             *     also_at: null|string,
             * } $row
             */

            /** @var list<string> $alsoAt */
            $alsoAt = $row['also_at'] !== null ? json_decode($row['also_at'], true, flags: JSON_THROW_ON_ERROR) : [];

            $box = $boxes[$row['item_id']] ?? null;

            return new EventOfferChoice(
                itemId: $row['item_id'],
                puzzleId: $box === null ? $row['puzzle_id'] : null,
                puzzleName: $box->name ?? $row['puzzle_name'],
                searchNames: $box === null ? $row['search_names'] : $row['search_names'] . PuzzleSearchKeys::boxNames($box->name, new PuzzleNames()),
                piecesCount: $box === null ? $row['pieces_count'] : null,
                manufacturerName: $box === null ? $row['manufacturer_name'] : null,
                image: $box === null ? $row['image'] : null,
                imageRatio: $box === null && $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                listingType: ListingType::from($row['listing_type']),
                price: $row['price'] !== null ? (float) $row['price'] : null,
                condition: PuzzleCondition::from($row['condition']),
                reserved: (bool) $row['reserved'],
                bringing: (bool) $row['bringing'],
                alsoAt: $alsoAt,
                box: $box,
            );
        }, $rows);
    }
}
