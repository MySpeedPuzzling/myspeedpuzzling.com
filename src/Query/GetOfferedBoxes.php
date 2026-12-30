<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Results\PuzzleInBox;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * What offers of a whole box show (docs/features/multi-box/README.md "What an offer of a box shows"). Asked only by a page that
 * has such an offer, so a page without one costs no statement more. Who may see the offer at all is SecretPuzzlesOnLists'
 * question, asked before.
 */
readonly final class GetOfferedBoxes
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<null|string> $offerIds
     * @param null|string $event a competition whose rounds may keep the picture of a puzzle back (the marketplace at an event)
     * @return array<string, OfferedBox> by offer - without those that are no offer of a box
     */
    public function ofOffers(array $offerIds, null|string $event = null): array
    {
        $offerIds = array_values(array_filter($offerIds, static fn (null|string $id): bool => $id !== null && Uuid::isValid($id)));

        if ($offerIds === []) {
            return [];
        }

        $hidden = static fn (string $puzzle): string => "COALESCE(GREATEST({$puzzle}.hide_until, {$puzzle}.hide_image_until) > :now::timestamp, false)";
        [$keptAtEvent, $kept] = $event === null
            ? ['', 'false']
            : [RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin('puzzle', ':event', 'event_picture'), 'event_picture.kept IS TRUE'];

        /**
         * @var list<array{
         *     offer_id: string,
         *     box_name: string,
         *     box_id: null|string,
         *     box_image: null|string,
         *     box_shows: int,
         *     box_hides_one: bool,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_image: null|string,
         *     pieces_count: int,
         *     brand_name: null|string,
         *     is_hidden: bool,
         *     picture_kept: bool,
         *     still_in_box: bool,
         * }> $rows
         */
        $rows = $this->database
            ->executeQuery(<<<SQL
SELECT
    offer.id AS offer_id,
    offer.box_name,
    offer.puzzle_box_id AS box_id,
    puzzle_box.image AS box_image,
    in_catalogue.shown AS box_shows,
    in_catalogue.hides_one AS box_hides_one,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.image AS puzzle_image,
    puzzle.pieces_count,
    manufacturer.name AS brand_name,
    {$hidden('puzzle')} AS is_hidden,
    {$kept} AS picture_kept,
    still_there.id IS NOT NULL AS still_in_box
FROM sell_swap_list_item offer
LEFT JOIN puzzle_box ON puzzle_box.id = offer.puzzle_box_id
CROSS JOIN LATERAL (
    SELECT
        count(*) FILTER (WHERE held.approved = true AND NOT {$hidden('held')}) AS shown,
        COALESCE(bool_or({$hidden('held')}), false) AS hides_one
    FROM puzzle_box_item place
    INNER JOIN puzzle held ON held.id = place.puzzle_id
    WHERE place.puzzle_box_id = offer.puzzle_box_id
) in_catalogue
CROSS JOIN LATERAL (
    SELECT offer.puzzle_id, 0 AS position
    UNION ALL
    SELECT other_puzzle.puzzle_id, other_puzzle.position
    FROM sell_swap_list_item_box_puzzle other_puzzle
    WHERE other_puzzle.listing_id = offer.id
) inside
INNER JOIN puzzle ON puzzle.id = inside.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
-- One row at most (its unique key); as an EXISTS among the columns it read the whole table once
LEFT JOIN puzzle_box_item still_there ON still_there.puzzle_box_id = offer.puzzle_box_id AND still_there.puzzle_id = puzzle.id
{$keptAtEvent}
WHERE offer.id = ANY(:offerIds) AND offer.box_name IS NOT NULL
ORDER BY offer.id, inside.position, puzzle.id
SQL, [
                'offerIds' => '{' . implode(',', $offerIds) . '}',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                ...($event === null ? [] : ['event' => $event]),
            ])
            ->fetchAllAssociative();

        $ofOffer = [];

        foreach ($rows as $row) {
            $ofOffer[$row['offer_id']][] = $row;
        }

        return array_map(static function (array $rows): OfferedBox {
            $puzzles = [];
            // The photo shows every puzzle inside, so it needs all of them, and none of them hidden
            $showsPhoto = $rows[0]['box_hides_one'] === false;

            foreach ($rows as $row) {
                $showsPhoto = $showsPhoto && $row['still_in_box'] && $row['is_hidden'] === false && $row['picture_kept'] === false;

                if ($row['is_hidden']) {
                    continue;
                }

                $puzzles[] = new PuzzleInBox(
                    puzzleId: $row['puzzle_id'],
                    puzzleName: $row['puzzle_name'],
                    puzzleImage: $row['picture_kept'] ? null : $row['puzzle_image'],
                    piecesCount: $row['pieces_count'],
                    label: null,
                    wholeAsOne: false,
                    number: count($puzzles) + 1,
                    brandName: $row['brand_name'],
                );
            }

            return new OfferedBox(
                name: $rows[0]['box_name'],
                puzzles: $puzzles,
                image: $showsPhoto ? $rows[0]['box_image'] : null,
                // GetPuzzleBoxes shows no box with fewer than two
                boxId: $rows[0]['box_shows'] > 1 ? $rows[0]['box_id'] : null,
            );
        }, $ofOffer);
    }

    /**
     * A box that was sold: the same puzzles, but a sale does not know which box of the catalogue it was, so there is no photo.
     *
     * @param array<null|string> $saleIds
     * @return array<string, OfferedBox> by sale - without those of one puzzle; asks nothing without a sale
     */
    public function ofSales(array $saleIds): array
    {
        $saleIds = array_values(array_filter($saleIds, static fn (null|string $id): bool => $id !== null && Uuid::isValid($id)));

        if ($saleIds === []) {
            return [];
        }

        /**
         * @var list<array{
         *     sale_id: string,
         *     box_name: string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_image: null|string,
         *     pieces_count: int,
         *     brand_name: null|string,
         *     is_hidden: bool,
         * }> $rows
         */
        $rows = $this->database
            ->executeQuery(<<<SQL
SELECT
    sale.id AS sale_id,
    sale.box_name,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.image AS puzzle_image,
    puzzle.pieces_count,
    manufacturer.name AS brand_name,
    COALESCE(GREATEST(puzzle.hide_until, puzzle.hide_image_until) > :now::timestamp, false) AS is_hidden
FROM sold_swapped_item sale
CROSS JOIN LATERAL (
    SELECT sale.puzzle_id, 0 AS position
    UNION ALL
    SELECT other_puzzle.puzzle_id, other_puzzle.position
    FROM sold_swapped_item_box_puzzle other_puzzle
    WHERE other_puzzle.sale_id = sale.id
) inside
INNER JOIN puzzle ON puzzle.id = inside.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE sale.id = ANY(:saleIds) AND sale.box_name IS NOT NULL
ORDER BY sale.id, inside.position, puzzle.id
SQL, [
                'saleIds' => '{' . implode(',', $saleIds) . '}',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        $ofSale = [];
        $names = [];

        foreach ($rows as $row) {
            $names[$row['sale_id']] = $row['box_name'];
            $ofSale[$row['sale_id']] ??= [];

            if ($row['is_hidden'] === false) {
                $ofSale[$row['sale_id']][] = new PuzzleInBox(
                    puzzleId: $row['puzzle_id'],
                    puzzleName: $row['puzzle_name'],
                    puzzleImage: $row['puzzle_image'],
                    piecesCount: $row['pieces_count'],
                    label: null,
                    wholeAsOne: false,
                    number: count($ofSale[$row['sale_id']]) + 1,
                    brandName: $row['brand_name'],
                );
            }
        }

        $boxes = [];

        foreach ($ofSale as $saleId => $puzzles) {
            $boxes[$saleId] = new OfferedBox($names[$saleId], $puzzles);
        }

        return $boxes;
    }

    /**
     * Is one of the puzzles somebody writes about not out yet - also one hidden by hand (Puzzle::isHiddenAt()), whichever of the box
     */
    public function hidesOne(ChatOffer $offer): bool
    {
        return $this->database
            ->executeQuery(<<<SQL
SELECT EXISTS (
    SELECT 1
    FROM (
        SELECT CAST(:first AS UUID) AS puzzle_id
        UNION ALL
        SELECT puzzle_id FROM sell_swap_list_item_box_puzzle WHERE listing_id = CAST(:offer AS UUID)
    ) inside
    INNER JOIN puzzle ON puzzle.id = inside.puzzle_id
    WHERE puzzle.hide_until > :now::timestamp
)
SQL, [
                'first' => $offer->puzzleId,
                'offer' => $offer->offerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchOne() === true;
    }

    /**
     * Every puzzle of these offers but the first, the hidden ones too: to ask who may see the offer, never to show
     *
     * @param list<string> $offerIds
     * @return array<string, non-empty-list<string>> by offer - asks nothing without one
     */
    public function otherPuzzleIds(array $offerIds): array
    {
        if ($offerIds === []) {
            return [];
        }

        /** @var list<array{listing_id: string, puzzle_id: string}> $rows */
        $rows = $this->database
            ->executeQuery(
                'SELECT listing_id, puzzle_id FROM sell_swap_list_item_box_puzzle WHERE listing_id = ANY(:offerIds)',
                ['offerIds' => '{' . implode(',', $offerIds) . '}'],
            )
            ->fetchAllAssociative();

        $ofOffer = [];

        foreach ($rows as $row) {
            $ofOffer[$row['listing_id']][] = $row['puzzle_id'];
        }

        return $ofOffer;
    }
}
