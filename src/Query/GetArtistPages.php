<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Results\ArtistDirectoryEntry;
use SpeedPuzzling\Web\Results\ArtistPageStats;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleArtists;

/**
 * The public artist pages (docs/features/artists/README.md "P4"): the A-Z list, an artist's page with its puzzles,
 * and the sitemap. **A puzzle kept secret (`PuzzleArtists::sqlHidden()` - hidden, or its picture hidden) is never
 * listed nor counted anywhere here**: its artists would tell what the picture is. That is stricter than the brand
 * pages (which list a puzzle whose picture alone is hidden) on purpose.
 */
readonly final class GetArtistPages
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistNotFound
     */
    public function bySlug(string $slug): ArtistPageStats
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $row = $this->database->executeQuery(<<<SQL
SELECT
    artist.id,
    artist.name,
    artist.slug,
    artist.photo,
    artist.bio,
    artist.country_code,
    artist.links,
    artist.other_names,
    artist.updated_at,
    COUNT(puzzle.id) AS puzzles_count,
    COALESCE(SUM(puzzle_statistics.solved_times_count), 0) AS solves_count,
    COUNT(DISTINCT puzzle.manufacturer_id) AS brands_count,
    COUNT(puzzle_artist.puzzle_id) AS all_puzzles_count
FROM artist
LEFT JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
LEFT JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id AND NOT {$hidden}
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
WHERE artist.slug = :slug
GROUP BY artist.id
SQL, [
            'slug' => $slug,
            'now' => $this->now(),
        ])->fetchAssociative();

        if ($row === false) {
            throw new ArtistNotFound();
        }

        /**
         * @var array{
         *     id: string,
         *     name: string,
         *     slug: string,
         *     photo: null|string,
         *     bio: null|string,
         *     country_code: null|string,
         *     links: null|string,
         *     other_names: string,
         *     updated_at: string,
         *     puzzles_count: int,
         *     solves_count: int|string,
         *     brands_count: int,
         *     all_puzzles_count: int,
         * } $row
         */

        // An artist only secret puzzles have does not exist for anybody yet - its name alone would tell something of
        // them (the picker leaves it out the same way, GetArtists). One without any puzzle (just added) has its page.
        if ($row['puzzles_count'] === 0 && $row['all_puzzles_count'] > 0) {
            throw new ArtistNotFound();
        }

        $bio = $row['bio'] !== null ? trim($row['bio']) : null;

        return new ArtistPageStats(
            artistId: $row['id'],
            name: $row['name'],
            slug: $row['slug'],
            photo: $row['photo'] !== null && $row['photo'] !== '' ? $row['photo'] : null,
            bio: $bio !== '' ? $bio : null,
            country: CountryCode::fromCode($row['country_code']),
            links: ArtistPageStats::safeLinks($row['links']),
            puzzlesCount: $row['puzzles_count'],
            solvesCount: (int) $row['solves_count'],
            brandsCount: $row['brands_count'],
            updatedAt: new DateTimeImmutable($row['updated_at']),
            otherNames: ArtistDirectoryEntry::otherNamesFromJson($row['other_names']),
        );
    }

    /**
     * How many of the artist's puzzles each quick-pick chip would list, by the chip's key in PiecesRange::PRESETS
     * ("99-100", "500", "2000-" - a class count like "500" is its class, 495-505). PHP turns a key like "500" into an
     * int - look it up by the string, PHP casts it the same way.
     *
     * @return array<int|string, int>
     */
    public function piecesCounts(string $artistId): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');
        $columns = [];
        $params = [];
        $keys = array_map(strval(...), array_keys(PiecesRange::PRESETS));

        foreach (PiecesRange::presets() as $index => $preset) {
            $params[$index] = $keys[$index];
            $conditions = [];

            if ($preset->minPieces !== null) {
                $conditions[] = 'puzzle.pieces_count >= ' . $preset->minPieces;
            }

            if ($preset->maxPieces !== null) {
                $conditions[] = 'puzzle.pieces_count <= ' . $preset->maxPieces;
            }

            $columns[] = sprintf('COUNT(*) FILTER (WHERE %s) AS preset_%d', $conditions === [] ? 'true' : implode(' AND ', $conditions), $index);
        }

        $columnsSql = implode(",\n    ", $columns);

        $row = $this->database->executeQuery(<<<SQL
SELECT
    {$columnsSql}
FROM puzzle_artist
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE puzzle_artist.artist_id = :artistId
    AND NOT {$hidden}
SQL, [
            'artistId' => $artistId,
            'now' => $this->now(),
        ])->fetchAssociative();

        $counts = [];

        foreach ($params as $index => $param) {
            $count = is_array($row) ? $row['preset_' . $index] ?? 0 : 0;
            $counts[$param] = is_int($count) ? $count : 0;
        }

        return $counts;
    }

    /**
     * The brands that published the artist's puzzles, most puzzles first.
     *
     * @return list<array{name: string, slug: null|string, logo: null|string, puzzlesCount: int}>
     */
    public function brands(string $artistId, int $limit = 12): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT manufacturer.name, manufacturer.slug, manufacturer.logo, COUNT(*) AS puzzles_count
FROM puzzle_artist
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE puzzle_artist.artist_id = :artistId
    AND NOT {$hidden}
GROUP BY manufacturer.id
ORDER BY puzzles_count DESC, manufacturer.name, manufacturer.id
LIMIT :limit
SQL, [
            'artistId' => $artistId,
            'now' => $this->now(),
            'limit' => $limit,
        ])->fetchAllAssociative();

        return array_map(static function (array $row): array {
            assert(is_string($row['name']) && is_int($row['puzzles_count']));

            return [
                'name' => $row['name'],
                // An unapproved brand has no page of its own yet (brand_puzzles is for approved brands)
                'slug' => is_string($row['slug']) ? $row['slug'] : null,
                'logo' => is_string($row['logo']) ? $row['logo'] : null,
                'puzzlesCount' => $row['puzzles_count'],
            ];
        }, $rows);
    }

    /**
     * One page of the artist's puzzles - most solved first, then by name and id (a total order: no puzzle skipped or
     * repeated between two pages), in the catalogue pages' row shape so the list items are the same.
     *
     * @return list<PuzzleOverview>
     */
    public function puzzles(string $artistId, PiecesRange $pieces, int $offset, int $limit): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $query = <<<SQL
WITH page AS (
    SELECT
        puzzle.id,
        COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times,
        puzzle.name
    FROM puzzle_artist
    INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
    LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
    WHERE puzzle_artist.artist_id = :artistId
        AND NOT {$hidden}
        AND (:minPieces::int IS NULL OR puzzle.pieces_count >= :minPieces)
        AND (:maxPieces::int IS NULL OR puzzle.pieces_count <= :maxPieces)
    ORDER BY solved_times DESC, puzzle.name COLLATE "C", puzzle.id
    LIMIT :limit OFFSET :offset
)
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.image AS puzzle_image,
    puzzle.image_ratio AS puzzle_image_ratio,
    puzzle.hide_image_until,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.pieces_count,
    puzzle.is_available,
    puzzle.approved AS puzzle_approved,
    manufacturer.id AS manufacturer_id,
    manufacturer.name AS manufacturer_name,
    manufacturer.slug AS manufacturer_slug,
    puzzle.ean AS puzzle_ean,
    puzzle.identification_number AS puzzle_identification_number,
    page.solved_times,
    puzzle_statistics.average_time_solo,
    puzzle_statistics.fastest_time_solo,
    NULLIF(puzzle_statistics.median_time_solo, puzzle_statistics.fastest_time_solo) AS usual_time_solo,
    puzzle_statistics.average_time_duo,
    puzzle_statistics.fastest_time_duo,
    puzzle_statistics.average_time_team,
    puzzle_statistics.fastest_time_team
FROM page
INNER JOIN puzzle ON puzzle.id = page.id
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
ORDER BY page.solved_times DESC, page.name COLLATE "C", page.id
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'now' => $this->now(),
                'artistId' => $artistId,
                'minPieces' => $pieces->minPieces,
                'maxPieces' => $pieces->maxPieces,
                'limit' => $limit,
                'offset' => $offset,
            ])
            ->fetchAllAssociative();

        $now = $this->clock->now();

        return array_map(static function (array $row) use ($now): PuzzleOverview {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_alternative_names: string,
             *     puzzle_approved: bool,
             *     manufacturer_id: string,
             *     manufacturer_name: string,
             *     manufacturer_slug: null|string,
             *     pieces_count: int,
             *     average_time_solo: null|string,
             *     fastest_time_solo: null|int,
             *     usual_time_solo: null|int,
             *     average_time_duo: null|string,
             *     fastest_time_duo: null|int,
             *     average_time_team: null|string,
             *     fastest_time_team: null|int,
             *     solved_times: int,
             *     is_available: bool,
             *     puzzle_ean: null|string,
             *     puzzle_identification_number: null|string,
             *     hide_image_until: null|string,
             * } $row
             */

            return PuzzleOverview::fromDatabaseRow($row, $now);
        }, $data);
    }

    public function countPuzzles(string $artistId, PiecesRange $pieces): int
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(*)
FROM puzzle_artist
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE puzzle_artist.artist_id = :artistId
    AND NOT {$hidden}
    AND (:minPieces::int IS NULL OR puzzle.pieces_count >= :minPieces)
    AND (:maxPieces::int IS NULL OR puzzle.pieces_count <= :maxPieces)
SQL, [
            'now' => $this->now(),
            'artistId' => $artistId,
            'minPieces' => $pieces->minPieces,
            'maxPieces' => $pieces->maxPieces,
        ])->fetchOne();
        assert(is_int($count));

        return $count;
    }

    /**
     * The A-Z list: every artist with at least one puzzle that is not kept secret (an artist without one is reachable
     * by its URL, never listed), sorted by name with accents ignored. `$query` keeps the artists whose folded name
     * contains it - main or other name, the same comparison as the picker.
     *
     * @return list<ArtistDirectoryEntry>
     */
    public function directory(string $query = ''): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');
        $key = ArtistName::key($query);
        $parameters = ['now' => $this->now()];
        $condition = '';

        if ($key !== '') {
            $condition = 'AND ' . ArtistName::sqlMatches('artist', 'pattern');
            $parameters['pattern'] = ArtistName::likePattern($key);
        }

        $rows = $this->database->executeQuery(<<<SQL
SELECT
    artist.name,
    artist.slug,
    artist.other_names,
    upper(left(immutable_unaccent(artist.name), 1)) AS first_letter,
    COUNT(*) AS puzzles_count
FROM artist
INNER JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE NOT {$hidden}
    {$condition}
GROUP BY artist.id
ORDER BY lower(immutable_unaccent(artist.name)), artist.slug
SQL, $parameters)->fetchAllAssociative();

        return array_map(static function (array $row): ArtistDirectoryEntry {
            assert(is_string($row['name']) && is_string($row['slug']) && is_string($row['first_letter']) && is_int($row['puzzles_count']));

            return new ArtistDirectoryEntry(
                name: $row['name'],
                slug: $row['slug'],
                letter: preg_match('/^[A-Z]$/', $row['first_letter']) === 1 ? $row['first_letter'] : ArtistDirectoryEntry::OTHER_LETTER,
                puzzlesCount: $row['puzzles_count'],
                otherNames: ArtistDirectoryEntry::otherNamesFromJson($row['other_names'] ?? null),
            );
        }, $rows);
    }

    /**
     * Every artist page the sitemap lists - the indexable ones (ArtistPageStats::isIndexableArtist()), with the day
     * the artist was last changed.
     *
     * @return list<array{slug: string, updatedAt: DateTimeImmutable}>
     */
    public function indexableForSitemap(): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT artist.slug, artist.updated_at, COUNT(*) AS puzzles_count
FROM artist
INNER JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE NOT {$hidden}
GROUP BY artist.id
HAVING COUNT(*) >= :minPuzzles
ORDER BY artist.slug
SQL, [
            'now' => $this->now(),
            'minPuzzles' => ArtistPageStats::MIN_INDEXABLE_PUZZLES,
        ])->fetchAllAssociative();

        $pages = [];

        foreach ($rows as $row) {
            assert(is_string($row['slug']) && is_string($row['updated_at']) && is_int($row['puzzles_count']));

            if (ArtistPageStats::isIndexableArtist($row['puzzles_count']) === false) {
                continue;
            }

            $pages[] = ['slug' => $row['slug'], 'updatedAt' => new DateTimeImmutable($row['updated_at'])];
        }

        return $pages;
    }

    /**
     * The current slug of the artist an old slug (a rename, a merge - artist_slug_redirect) now belongs to.
     */
    public function redirectedSlug(string $slug): null|string
    {
        $targetSlug = $this->database->executeQuery(<<<SQL
SELECT artist.slug
FROM artist_slug_redirect
INNER JOIN artist ON artist.id = artist_slug_redirect.artist_id
WHERE artist_slug_redirect.slug = :slug
SQL, ['slug' => $slug])->fetchOne();

        return is_string($targetSlug) && $targetSlug !== $slug ? $targetSlug : null;
    }

    /**
     * Whether the A-Z list lists anything (an artist with a puzzle that is not kept secret, directory()'s rule) -
     * without one the list is `noindex` and left out of the sitemap, like the organizations directory
     */
    public function anyListed(): bool
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        return (bool) $this->database->fetchOne(<<<SQL
SELECT EXISTS (
    SELECT 1
    FROM puzzle_artist
    INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
    WHERE NOT {$hidden}
)
SQL, ['now' => $this->now()]);
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
