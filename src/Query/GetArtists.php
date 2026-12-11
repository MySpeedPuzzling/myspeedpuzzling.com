<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ArtistOption;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\PuzzleArtists;

/**
 * Artists with their puzzle counts (docs/features/artists/README.md): the picker's remote search (artist_autocomplete)
 * and the moderators' artist list. A puzzle kept hidden (PuzzleArtists::sqlHidden()) is never counted - its artists are
 * masked wherever its codes are, and a count would tell it exists.
 */
readonly final class GetArtists
{
    public const int AUTOCOMPLETE_LIMIT = 20;

    public const int FILTER_LIMIT = 20;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The picker's options: the artists whose folded name - main or other (ArtistName::sqlMatches()) - contains the folded query (an empty query: the most common
     * ones), most puzzles first, then by name.
     *
     * @return list<ArtistOption>
     */
    public function autocomplete(string $query, int $limit = self::AUTOCOMPLETE_LIMIT): array
    {
        return $this->search($query, $limit, withAllPuzzles: false);
    }

    /**
     * The moderators' list (/admin/artists) - with every puzzle counted as well.
     *
     * @return list<ArtistOption>
     */
    public function forModerators(string $query, int $limit = 200): array
    {
        return $this->search($query, $limit, withAllPuzzles: true);
    }

    public function byId(string $artistId): null|ArtistOption
    {
        if (Uuid::isValid($artistId) === false) {
            return null;
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $row = $this->database->executeQuery(<<<SQL
SELECT
    artist.id,
    artist.name,
    artist.slug,
    artist.other_names,
    COUNT(puzzle.id) FILTER (WHERE NOT {$hidden}) AS puzzles_count,
    COUNT(puzzle.id) AS all_puzzles_count
FROM artist
LEFT JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
LEFT JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE artist.id = :artistId
GROUP BY artist.id
SQL, [
            'artistId' => $artistId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAssociative();

        return is_array($row) ? ArtistOption::fromDatabaseRow($row) : null;
    }

    /**
     * The artist's puzzles on its moderators' page - the hidden ones only counted there (ArtistOption), like every
     * secret puzzle stays out of the moderators' lists.
     *
     * @return list<array{puzzleId: string, name: string, piecesCount: int, manufacturerName: null|string}>
     */
    public function puzzlesForModerators(string $artistId, int $limit = 200): array
    {
        if (Uuid::isValid($artistId) === false) {
            return [];
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT puzzle.id, puzzle.name, puzzle.pieces_count, manufacturer.name AS manufacturer_name
FROM puzzle_artist
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE puzzle_artist.artist_id = :artistId
    AND NOT {$hidden}
ORDER BY manufacturer.name, puzzle.name, puzzle.pieces_count, puzzle.id
LIMIT :limit
SQL, [
            'artistId' => $artistId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ])->fetchAllAssociative();

        return array_map(static function (array $row): array {
            assert(is_string($row['id']) && is_string($row['name']) && is_int($row['pieces_count']));

            return [
                'puzzleId' => $row['id'],
                'name' => $row['name'],
                'piecesCount' => $row['pieces_count'],
                'manufacturerName' => is_string($row['manufacturer_name']) ? $row['manufacturer_name'] : null,
            ];
        }, $rows);
    }

    /**
     * Every puzzle of the artist, the secret ones too - the record locks a merge must hold (MergeArtists).
     *
     * @return list<string>
     */
    public function puzzleIdsOf(string $artistId): array
    {
        if (Uuid::isValid($artistId) === false) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT puzzle_id FROM puzzle_artist WHERE artist_id = :artistId ORDER BY puzzle_id',
            ['artistId' => $artistId],
        );

        return $ids;
    }

    /**
     * The names of the given artists, by id (lower case) - what a re-rendered picker shows for its values. Ids of no
     * artist are left out.
     *
     * @param list<string> $artistIds
     * @return array<string, string>
     */
    public function namesByIds(array $artistIds): array
    {
        $artistIds = array_values(array_unique(array_filter($artistIds, Uuid::isValid(...))));

        if ($artistIds === []) {
            return [];
        }

        $rows = $this->database->executeQuery(
            'SELECT artist.id, artist.name FROM artist WHERE artist.id IN (:artistIds)',
            ['artistIds' => $artistIds],
            ['artistIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $names = [];

        foreach ($rows as $row) {
            assert(is_string($row['id']) && is_string($row['name']));
            $names[strtolower($row['id'])] = $row['name'];
        }

        return $names;
    }

    /**
     * The picked artists of a picker shown again (ArtistPickerType): name and how many puzzles each has, counted like
     * the picker's options (never a secret puzzle) - so a reviewer sees "Tom Wood (12)" on a chosen artist too and
     * can tell a known artist from a name just typed (Vroni, 2026-12-06). One statement, by lower-case id.
     *
     * @param array<string> $artistIds
     *
     * @return array<string, array{name: string, count: int}>
     */
    public function pickedByIds(array $artistIds): array
    {
        $artistIds = array_values(array_unique(array_map(strtolower(...), array_filter($artistIds, Uuid::isValid(...)))));

        if ($artistIds === []) {
            return [];
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT artist.id, artist.name, COUNT(puzzle.id) FILTER (WHERE NOT {$hidden}) AS puzzles_count
FROM artist
LEFT JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
LEFT JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE artist.id = ANY(:artistIds::uuid[])
GROUP BY artist.id
SQL, [
            'artistIds' => '{' . implode(',', $artistIds) . '}',
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        $picked = [];

        foreach ($rows as $row) {
            assert(is_string($row['id']) && is_string($row['name']));
            $picked[strtolower($row['id'])] = [
                'name' => $row['name'],
                'count' => is_numeric($row['puzzles_count']) ? (int) $row['puzzles_count'] : 0,
            ];
        }

        return $picked;
    }

    /**
     * The public artist filters' options (/puzzle, artist_filter_options) and the global search's artists: only artists
     * with at least one puzzle that is not kept secret (PuzzleArtists::sqlHidden()) - the artists the public list shows,
     * never one only secret puzzles have, nor a name nobody's puzzle carries yet. The folded name contains the folded
     * query (an empty query: the most common ones), most such puzzles first, then by name.
     *
     * @return list<ArtistOption>
     */
    public function forFilter(string $query, int $limit = self::FILTER_LIMIT): array
    {
        return array_map(static fn (array $row): ArtistOption => ArtistOption::fromDatabaseRow($row, $query), $this->filterRows($query, $limit, withTotal: false));
    }

    /**
     * The site search's artists (docs/features/site-search.md): forFilter()'s rows and how many artists match in all - a
     * window count over the very same statement, so an artist only secret puzzles have is never counted
     *
     * @return array{list<ArtistOption>, int}
     */
    public function forFilterCounted(string $query, int $limit): array
    {
        $rows = $this->filterRows($query, $limit, withTotal: true);
        $total = is_numeric($rows[0]['total_count'] ?? null) ? (int) $rows[0]['total_count'] : 0;

        return [array_map(static fn (array $row): ArtistOption => ArtistOption::fromDatabaseRow($row, $query), $rows), $total];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filterRows(string $query, int $limit, bool $withTotal): array
    {
        $key = ArtistName::key($query);
        $hidden = PuzzleArtists::sqlHidden('puzzle');
        $condition = $key !== '' ? 'AND ' . ArtistName::sqlMatches('artist', 'pattern') : '';
        // Counted before LIMIT - one row per artist
        $total = $withTotal ? ', COUNT(*) OVER () AS total_count' : '';

        $parameters = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
        ];

        if ($key !== '') {
            $parameters['pattern'] = ArtistName::likePattern($key);
        }

        return $this->database->executeQuery(<<<SQL
SELECT artist.id, artist.name, artist.slug, artist.other_names, COUNT(*) AS puzzles_count{$total}
FROM artist
INNER JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
WHERE NOT {$hidden}
    {$condition}
GROUP BY artist.id
ORDER BY puzzles_count DESC, artist.name, artist.id
LIMIT :limit
SQL, $parameters)->fetchAllAssociative();
    }

    /**
     * The active artist filter's label: the artist, only while it has a puzzle that is not kept secret (forFilter()'s
     * rule) - null for an unknown id or an artist only secret puzzles have, which a filter never names.
     */
    public function forFilterLabel(string $artistId): null|ArtistOption
    {
        $artist = $this->byId($artistId);

        return $artist !== null && $artist->puzzlesCount > 0 ? $artist : null;
    }

    /**
     * The artists of many puzzles in one statement, by puzzle id (lower case), each list in order - a list page's
     * batch read (API v1 cards, the profile's results). A puzzle kept secret (PuzzleArtists::sqlHidden()) and a
     * puzzle without artists are left out: their artists are masked wherever their codes are.
     *
     * @param array<string> $puzzleIds duplicates are fine
     *
     * @return array<string, PuzzleArtists>
     */
    public function ofPuzzles(array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), array_filter($puzzleIds, Uuid::isValid(...)))));

        if ($puzzleIds === []) {
            return [];
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT puzzle_artist.puzzle_id, artist.id, artist.name, artist.other_names
FROM puzzle_artist
INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
INNER JOIN artist ON artist.id = puzzle_artist.artist_id
WHERE puzzle_artist.puzzle_id = ANY(:puzzleIds::uuid[])
    AND NOT {$hidden}
ORDER BY puzzle_artist.puzzle_id, puzzle_artist.position, puzzle_artist.artist_id
SQL, [
            // One array parameter, however long the list (a profile's whole history: thousands) - validated UUIDs only
            'puzzleIds' => '{' . implode(',', $puzzleIds) . '}',
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        $artists = [];

        foreach ($rows as $row) {
            assert(is_string($row['puzzle_id']) && is_string($row['id']) && is_string($row['name']));
            $artists[strtolower($row['puzzle_id'])][] = PuzzleArtists::entry(strtolower($row['id']), $row['name'], otherNames: $row['other_names'] ?? null);
        }

        return array_map(static fn (array $list): PuzzleArtists => new PuzzleArtists($list), $artists);
    }

    /**
     * @return list<ArtistOption>
     */
    private function search(string $query, int $limit, bool $withAllPuzzles): array
    {
        $key = ArtistName::key($query);
        $hidden = PuzzleArtists::sqlHidden('puzzle');
        $allPuzzles = $withAllPuzzles ? ', COUNT(puzzle.id) AS all_puzzles_count' : '';
        // The picker never names an artist only secret puzzles have - that alone would tell something of them; one
        // without any puzzle (a name just added) is found. Moderators see every artist
        $notOnlySecret = $withAllPuzzles ? '' : "HAVING COUNT(puzzle.id) = 0 OR COUNT(puzzle.id) FILTER (WHERE NOT {$hidden}) > 0";
        $condition = $key !== '' ? 'WHERE ' . ArtistName::sqlMatches('artist', 'pattern') : '';

        $parameters = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
        ];

        if ($key !== '') {
            $parameters['pattern'] = ArtistName::likePattern($key);
        }

        $rows = $this->database->executeQuery(<<<SQL
SELECT
    artist.id,
    artist.name,
    artist.slug,
    artist.other_names,
    COUNT(puzzle.id) FILTER (WHERE NOT {$hidden}) AS puzzles_count{$allPuzzles}
FROM artist
LEFT JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
LEFT JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
{$condition}
GROUP BY artist.id
{$notOnlySecret}
ORDER BY puzzles_count DESC, artist.name, artist.id
LIMIT :limit
SQL, $parameters)->fetchAllAssociative();

        return array_map(static fn (array $row): ArtistOption => ArtistOption::fromDatabaseRow($row, $query), $rows);
    }
}
