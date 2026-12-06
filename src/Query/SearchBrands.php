<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchBrand;

/**
 * Brands for the site search (docs/features/site-search.md): approved brands with a hub (a slug) and at least one
 * puzzle shown in the catalogue, whose name contains the typed text (accents and case ignored, like the brand
 * directory's sort). A name equal to the text first, then one starting with it, then the brand with the most puzzles.
 * Names only - a brand's code or EAN prefix is what the puzzles group answers.
 */
readonly final class SearchBrands
{
    /**
     * One letter would match most brands - a brand is looked up from two characters
     */
    public const int MIN_LENGTH = 2;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The first $limit brands and how many match in all (the site search's chip count) - a window count over the very
     * same statement
     *
     * @return array{list<SiteSearchBrand>, int}
     */
    public function byName(string $search, int $limit): array
    {
        $search = trim($search);

        if (mb_strlen($search) < self::MIN_LENGTH) {
            return [[], 0];
        }

        // Typed % and _ are letters here, not wildcards
        $like = addcslashes(mb_strtolower($search), '\\%_');

        // One count per matching brand (a LATERAL, evaluated once per row - a correlated subquery in both the select and
        // the filter was evaluated twice); the manufacturer table is small (a few thousand rows), its scan is cheap
        $query = <<<SQL
SELECT brand.name, brand.slug, brand.logo, counted.puzzles_count, COUNT(*) OVER () AS total_count
FROM (
    SELECT manufacturer.id, manufacturer.name, manufacturer.slug, manufacturer.logo, lower(immutable_unaccent(manufacturer.name)) AS folded
    FROM manufacturer
    WHERE manufacturer.approved = true
        AND manufacturer.slug IS NOT NULL
        AND lower(immutable_unaccent(manufacturer.name)) LIKE '%' || lower(immutable_unaccent(:search)) || '%'
) brand
CROSS JOIN LATERAL (
    SELECT COUNT(*) AS puzzles_count
    FROM puzzle
    WHERE puzzle.manufacturer_id = brand.id
        AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
) counted
WHERE counted.puzzles_count > 0
ORDER BY
    CASE
        WHEN brand.folded = lower(immutable_unaccent(:exact)) THEN 0
        WHEN brand.folded LIKE lower(immutable_unaccent(:search)) || '%' THEN 1
        ELSE 2
    END,
    counted.puzzles_count DESC,
    brand.folded,
    brand.slug
LIMIT :limit
SQL;

        $rows = $this->database->executeQuery($query, [
            'search' => $like,
            // The equality compares the text as typed - the escaping is for LIKE only ("Puzzle_Co" stays exact)
            'exact' => $search,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ])->fetchAllAssociative();

        $total = is_numeric($rows[0]['total_count'] ?? null) ? (int) $rows[0]['total_count'] : 0;

        return [array_map(static function (array $row): SiteSearchBrand {
            /** @var array{name: string, slug: string, logo: null|string, puzzles_count: int|string, total_count: int|string} $row */
            return new SiteSearchBrand(
                name: $row['name'],
                slug: $row['slug'],
                logo: $row['logo'] !== '' ? $row['logo'] : null,
                puzzlesCount: (int) $row['puzzles_count'],
            );
        }, $rows), $total];
    }
}
