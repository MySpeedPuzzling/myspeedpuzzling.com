<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * The covers of the drifting puzzle wall (CommunityShowcase, docs/features/mobile-apps/guest-home.md - the apps' guest
 * Home now, the web homepage next). Puzzles only - nobody is named, no viewer matters.
 */
readonly final class GetShowcaseCovers
{
    // The wall's tiles are landscape (4:3-ish): a portrait or square cover cropped into one loses its picture
    public const float MIN_RATIO = 1.15;
    public const float MAX_RATIO = 1.9;

    /**
     * Licensed-character art never goes on the wall (decided 2026-12-07): a marketing collage of Disney / Marvel / … art
     * on the apps' first screen is an IP risk in App Review (guideline 5.2), and on the public homepage hero later too.
     * Matched on the puzzle's name and on its image's file name, which carries the licence where the name does not
     * ("Puzzling Emotions - Inside Out 2" = ravensburger-disney-pixar-…; `ILIKE`, `_` = any one letter, Pokémon / Pokemon;
     * a space also matches a dash or an underscore in the file name). Only the wall - the real solves in "Today in the
     * community" stay as they are.
     */
    // "Inside Out" = a Pixar film among the most solved covers, named and filed without the licence
    public const array LICENSED_NAME_PATTERNS = ['%disney%', '%pixar%', '%marvel%', '%star_wars%', '%harry_potter%', '%pok_mon%', '%inside_out%'];

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The image paths of the most solved approved puzzles with a landscape cover. A cover held back
     * (`hide_image_until`) or a puzzle still secret (`hide_until`, a competition's puzzle before its reveal) never shows.
     * Nor does licensed-character art (LICENSED_NAME_PATTERNS).
     *
     * @return list<string>
     */
    public function mostSolved(int $limit): array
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
    AND NOT (puzzle.name ILIKE ANY (ARRAY[:licensed]))
    AND NOT (puzzle.image ILIKE ANY (ARRAY[:licensed]))
ORDER BY puzzle_statistics.solved_times_count DESC, puzzle.id
LIMIT :limit
SQL;

        /** @var list<string> $images */
        $images = $this->database->executeQuery($query, [
            'minRatio' => self::MIN_RATIO,
            'maxRatio' => self::MAX_RATIO,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => $limit,
            'licensed' => self::LICENSED_NAME_PATTERNS,
        ], ['licensed' => ArrayParameterType::STRING])->fetchFirstColumn();

        return $images;
    }
}
