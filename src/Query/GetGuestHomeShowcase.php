<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Catalogue facts for the apps' guest Home (NativeGuestHome, docs/features/mobile-apps/guest-home.md): the covers of
 * its drifting puzzle wall and how many puzzles the catalogue holds. Puzzles only - nobody is named, no viewer matters.
 */
readonly final class GetGuestHomeShowcase
{
    // The wall's tiles are landscape (4:3-ish): a portrait or square cover cropped into one loses its picture
    public const float MIN_RATIO = 1.15;
    public const float MAX_RATIO = 1.9;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The image paths of the most solved puzzles with a landscape cover. A cover held back (`hide_image_until`) or a
     * puzzle still secret (`hide_until`, a competition's puzzle before its reveal) never shows.
     *
     * @return list<string>
     */
    public function wallCovers(int $limit): array
    {
        $query = <<<SQL
SELECT puzzle.image
FROM puzzle_statistics
INNER JOIN puzzle ON puzzle.id = puzzle_statistics.puzzle_id
WHERE puzzle_statistics.solved_times_count > 0
    AND puzzle.approved = true
    AND puzzle.image IS NOT NULL
    AND puzzle.image_ratio BETWEEN :minRatio AND :maxRatio
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= CAST(:now AS timestamp))
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS timestamp))
ORDER BY puzzle_statistics.solved_times_count DESC, puzzle.id
LIMIT :limit
SQL;

        /** @var list<string> $images */
        $images = $this->database->executeQuery($query, [
            'minRatio' => self::MIN_RATIO,
            'maxRatio' => self::MAX_RATIO,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ])->fetchFirstColumn();

        return $images;
    }

    /**
     * The puzzles of the catalogue - all of them but a secret one before its reveal (`hide_until`), the ones waiting
     * for approval too: the number Jan quotes (2026-12-07, 49,364 then); the wall shows approved covers only
     */
    public function cataloguePuzzles(): int
    {
        $query = <<<SQL
SELECT COUNT(*)
FROM puzzle
WHERE puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS timestamp)
SQL;

        $count = $this->database->executeQuery($query, [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }
}
