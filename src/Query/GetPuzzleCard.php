<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Results\PuzzleCard;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\OfferedPuzzle;

/**
 * The puzzle's card (docs/features/puzzle-card.md) in one statement by primary key: the numbers and the picture under the
 * same conditions as the puzzle's page (GetPuzzleOverview::byId()), the offers counted as there
 * (GetSellSwapListItems::countByPuzzleId()). Whether the viewer may see the puzzle at all is SecretPuzzleAccess's.
 */
readonly final class GetPuzzleCard
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     */
    public function byId(string $puzzleId): PuzzleCard
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $sellerNotHidden = $this->hiddenPlayers->sqlExclude('offer.player_id') . $this->secretPuzzlesOnLists->sqlOffer('offer') . $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $pairs = OfferedPuzzle::pairs();

        $boxPicture = GetPuzzlePictures::sqlBoxPicture('puzzle');

        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.name_language,
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.hide_until,
    COALESCE(puzzle.hide_image_until > :now::timestamp, false) AS picture_is_secret,
    COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times,
    puzzle_statistics.fastest_time_solo,
    NULLIF(puzzle_statistics.median_time_solo, puzzle_statistics.fastest_time_solo) AS usual_time_solo,
    puzzle_statistics.fastest_time_duo,
    puzzle_statistics.fastest_time_team,
    puzzle_difficulty.difficulty_tier,
    (
        SELECT COUNT(*)
        FROM {$pairs} offered
        JOIN sell_swap_list_item offer ON offer.id = offered.listing_id
        WHERE offered.puzzle_id = puzzle.id
            AND offer.published_on_marketplace = true
            {$sellerNotHidden}
    ) AS offers_count,
    {$boxPicture} AS box_picture
FROM puzzle
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
LEFT JOIN puzzle_difficulty ON puzzle_difficulty.puzzle_id = puzzle.id
WHERE puzzle.id = :puzzleId
SQL;

        /**
         * @var false|array{
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     name_language: null|string,
         *     pieces_count: int,
         *     manufacturer_name: string,
         *     puzzle_image: null|string,
         *     puzzle_image_ratio: null|string,
         *     hide_until: null|string,
         *     picture_is_secret: bool,
         *     solved_times: int,
         *     fastest_time_solo: null|int,
         *     usual_time_solo: null|int,
         *     fastest_time_duo: null|int,
         *     fastest_time_team: null|int,
         *     difficulty_tier: null|int,
         *     offers_count: int,
         *     box_picture: null|string,
         * } $row
         */
        $row = $this->database->fetchAssociative($query, [
            'puzzleId' => $puzzleId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return $row === false ? throw new PuzzleNotFound() : PuzzleCard::fromDatabaseRow($row, $this->clock->now());
    }
}
