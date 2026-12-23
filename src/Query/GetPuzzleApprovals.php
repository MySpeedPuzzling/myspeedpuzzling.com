<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\BrandSuggestion;
use SpeedPuzzling\Web\Results\ModerationBrandOption;
use SpeedPuzzling\Web\Results\PendingPuzzleApproval;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\ModerationBrandFilter;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use SpeedPuzzling\Web\Results\PuzzleDuplicateCandidate;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Read side of the puzzle approval queue (docs/features/puzzle-approvals.md).
 * Admin/moderator only, so no blocklist or private-profile filtering: the
 * adding player is shown to the people who review their puzzle. A secret competition puzzle (PuzzleSecrecy) is
 * left out everywhere until it is revealed - it cannot be approved before then anyway.
 */
readonly final class GetPuzzleApprovals
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function countPending(null|ModerationBrandFilter $filter = null): int
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $parameters = ['now' => $this->now()];
        $brandCondition = self::brandCondition($filter, $parameters);
        $count = $this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle p WHERE p.approved = false AND {$notSecret} {$brandCondition}",
            $parameters,
        );
        assert(is_int($count));

        return $count;
    }

    /**
     * Newest first, like the change and merge request queues.
     *
     * @return list<PendingPuzzleApproval>
     */
    public function pending(int $page = 1, null|ModerationBrandFilter $filter = null): array
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $parameters = [
            'limit' => self::PAGE_SIZE,
            'offset' => (max(1, $page) - 1) * self::PAGE_SIZE,
            'now' => $this->now(),
        ];
        $brandCondition = self::brandCondition($filter, $parameters);
        $rows = $this->database->fetchAllAssociative(
            self::pendingSelect() . <<<SQL
WHERE p.approved = false
    AND {$notSecret}
    {$brandCondition}
ORDER BY p.added_at DESC NULLS LAST, p.id DESC
LIMIT :limit OFFSET :offset
SQL,
            $parameters,
        );

        return array_map(PendingPuzzleApproval::fromDatabaseRow(...), $rows);
    }

    /**
     * The brand filter's choices: the brands of the waiting puzzles, new brands included, the most puzzles first, and
     * the selected one even with none left.
     *
     * @return list<ModerationBrandOption>
     */
    public function brands(ModerationBrandFilter $filter): array
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH listed AS (
    SELECT p.manufacturer_id, COUNT(*) AS items_count
    FROM puzzle p
    WHERE p.approved = false
        AND {$notSecret}
    GROUP BY p.manufacturer_id
)
SELECT m.id AS manufacturer_id, m.name AS manufacturer_name, m.logo AS manufacturer_logo, COALESCE(listed.items_count, 0) AS items_count
FROM manufacturer m
LEFT JOIN listed ON listed.manufacturer_id = m.id
WHERE listed.manufacturer_id IS NOT NULL OR m.id = CAST(:selectedBrandId AS uuid)
ORDER BY items_count DESC, m.name, m.id
SQL,
            ['now' => $this->now(), 'selectedBrandId' => $filter->brandId],
        );

        return array_map(ModerationBrandOption::fromDatabaseRow(...), $rows);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function brandCondition(null|ModerationBrandFilter $filter, array &$parameters): string
    {
        if ($filter === null || $filter->brandId === null) {
            return '';
        }

        $parameters['filterBrandId'] = $filter->brandId;

        return 'AND p.manufacturer_id = :filterBrandId';
    }

    /**
     * Any puzzle, approved or not - the detail page also explains an already
     * approved one (someone was faster, or it was merged in the meantime).
     */
    public function byPuzzleId(string $puzzleId): null|PendingPuzzleApproval
    {
        $row = $this->database->fetchAssociative(
            self::pendingSelect() . 'WHERE p.id = :puzzleId AND ' . PuzzleSecrecy::sqlNotSecret('p'),
            ['puzzleId' => $puzzleId, 'now' => $this->now()],
        );

        return $row === false ? null : PendingPuzzleApproval::fromDatabaseRow($row);
    }

    /**
     * Similar puzzles in the catalogue - candidates to compare, not duplicates: any shared barcode (a puzzle may
     * hold several; compared as the search keys store them, leading zeros aside - custom_puzzle_search_codes_trgm),
     * or the same piece count and a similar name. Names are compared one by one - the main title and every other
     * name of both puzzles (trigram similarity): the other puzzle's main title through custom_puzzle_name_trgm, its
     * other names on the puzzles of that piece count that have any. A shared barcode first, then the same brand -
     * one title is printed by many brands, so a name match from another brand is usually another puzzle. ~20 ms on
     * production data.
     *
     * @param list<string> $suggestedBrandIds Brands a new brand probably duplicates (brandSuggestions()) - their
     *                                        puzzles count as the same brand
     *
     * @return list<PuzzleDuplicateCandidate>
     */
    public function possibleDuplicates(string $puzzleId, array $suggestedBrandIds = [], int $limit = 6): array
    {
        return $this->duplicatesOf(
            <<<SQL
    SELECT
        id,
        pieces_count,
        manufacturer_id,
        ARRAY[name::text] || ARRAY(SELECT other ->> 'name' FROM jsonb_array_elements(alternative_names) AS other) AS names,
        ARRAY(SELECT line FROM unnest(string_to_array(search_codes, chr(10))) AS line WHERE line LIKE 'e:%') AS barcodes
    FROM puzzle
    WHERE id = :puzzleId
SQL,
            ['puzzleId' => $puzzleId],
            $suggestedBrandIds,
            $limit,
        );
    }

    /**
     * possibleDuplicates() of a puzzle that is not saved yet - the moderators' "Add puzzle" form, as it was filled in.
     *
     * @param null|string $manufacturerId null = a new brand
     *
     * @return list<PuzzleDuplicateCandidate>
     */
    public function possibleDuplicatesOfNew(string $name, PuzzleNames $alternativeNames, int $piecesCount, EanList $eans, null|string $manufacturerId, int $limit = 6): array
    {
        $names = [$name, ...array_map(static fn (PuzzleName $other): string => $other->name, $alternativeNames->all())];
        $barcodes = array_values(array_filter(
            explode("\n", PuzzleSearchKeys::codes($eans->toStored(), null) ?? ''),
            static fn (string $line): bool => str_starts_with($line, 'e:'),
        ));

        return $this->duplicatesOf(
            <<<SQL
    SELECT
        NULL::uuid AS id,
        :piecesCount::int AS pieces_count,
        :manufacturerId::uuid AS manufacturer_id,
        ARRAY(SELECT jsonb_array_elements_text(:names::jsonb)) AS names,
        ARRAY(SELECT jsonb_array_elements_text(:barcodes::jsonb)) AS barcodes
SQL,
            [
                'piecesCount' => $piecesCount,
                'manufacturerId' => $manufacturerId,
                'names' => json_encode($names, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'barcodes' => json_encode($barcodes, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ],
            [],
            $limit,
        );
    }

    /**
     * @param string $source SELECT of the one row compared: id, pieces_count, manufacturer_id, names, barcodes
     * @param array<string, null|string|int> $parameters of $source
     * @param list<string> $suggestedBrandIds
     *
     * @return list<PuzzleDuplicateCandidate>
     */
    private function duplicatesOf(string $source, array $parameters, array $suggestedBrandIds, int $limit): array
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $toldApart = GetPuzzleBoxAnswers::sqlToldApart('src.id', 'p.id');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH src AS MATERIALIZED (
{$source}
),
candidate AS (
    SELECT p.id
    FROM src
    CROSS JOIN unnest(src.barcodes) AS barcode
    INNER JOIN puzzle p ON p.search_codes LIKE '%' || chr(10) || barcode || chr(10) || '%'
    UNION
    -- Per name of the new puzzle, so each one is a lookup in custom_puzzle_name_trgm (OFFSET 0 keeps it one)
    SELECT similar_title.id
    FROM src
    CROSS JOIN unnest(src.names) AS src_name
    CROSS JOIN LATERAL (
        SELECT p.id FROM puzzle p WHERE p.pieces_count = src.pieces_count AND p.name % src_name OFFSET 0
    ) AS similar_title
    UNION
    SELECT p.id
    FROM src
    INNER JOIN puzzle p ON p.pieces_count = src.pieces_count
    WHERE p.alternative_names <> '[]'::jsonb
        AND EXISTS (
            SELECT 1
            FROM jsonb_array_elements(p.alternative_names) AS other
            CROSS JOIN unnest(src.names) AS src_name
            WHERE (other ->> 'name') % src_name
        )
)
SELECT
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    p.image,
    p.ean,
    p.identification_number,
    p.ean_absent_confirmed_at IS NOT NULL AS ean_absent,
    m.name AS manufacturer_name,
    p.approved,
    COALESCE(ps.solved_times_count, 0) AS solved_times,
    EXISTS (SELECT 1 FROM unnest(src.barcodes) AS barcode WHERE p.search_codes LIKE '%' || chr(10) || barcode || chr(10) || '%') AS same_ean,
    {$toldApart} AS told_apart,
    src.names[1] AS compared_name,
    (p.manufacturer_id IS NOT DISTINCT FROM src.manufacturer_id) AS same_brand,
    (p.manufacturer_id = ANY(:suggestedBrandIds::uuid[])) AS suggested_brand,
    (
        SELECT MAX(similarity(p_name, src_name))
        FROM unnest(ARRAY[p.name::text] || ARRAY(SELECT other ->> 'name' FROM jsonb_array_elements(p.alternative_names) AS other)) AS p_name
        CROSS JOIN unnest(src.names) AS src_name
    ) AS name_similarity
FROM candidate
INNER JOIN puzzle p ON p.id = candidate.id
CROSS JOIN src
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id
WHERE p.id IS DISTINCT FROM src.id
    AND {$notSecret}
ORDER BY
    same_ean DESC,
    COALESCE(p.manufacturer_id IS NOT DISTINCT FROM src.manufacturer_id OR p.manufacturer_id = ANY(:suggestedBrandIds::uuid[]), false) DESC,
    name_similarity DESC,
    p.approved DESC
LIMIT :limit
SQL,
            $parameters + [
                'limit' => $limit,
                'suggestedBrandIds' => '{' . implode(',', array_filter($suggestedBrandIds, Uuid::isValid(...))) . '}',
                'now' => $this->now(),
            ],
        );

        return array_map(PuzzleDuplicateCandidate::fromDatabaseRow(...), $rows);
    }

    /**
     * Approved brands a new brand most likely duplicates: a similar name, or an
     * EAN company prefix that matches the puzzle's EAN (the stronger signal -
     * players type the same brand many ways).
     *
     * @return list<BrandSuggestion>
     */
    public function brandSuggestions(string $manufacturerId, null|string $puzzleEan, int $limit = 5): array
    {
        $firstEan = trim(explode(',', $puzzleEan ?? '')[0]);

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH src AS (
    SELECT id, lower(name) AS name FROM manufacturer WHERE id = :manufacturerId
)
SELECT
    m.id AS manufacturer_id,
    m.name AS manufacturer_name,
    (SELECT COUNT(*) FROM puzzle WHERE puzzle.manufacturer_id = m.id) AS puzzles_count,
    (m.ean_prefix IS NOT NULL AND m.ean_prefix <> '' AND :ean <> '' AND :ean LIKE m.ean_prefix || '%') AS ean_prefix_matches
FROM manufacturer m
CROSS JOIN src
WHERE m.approved = true
    AND m.id <> src.id
    AND (
        similarity(lower(m.name), src.name) > 0.3
        OR lower(m.name) LIKE '%' || src.name || '%'
        OR src.name LIKE '%' || lower(m.name) || '%'
        OR (m.ean_prefix IS NOT NULL AND m.ean_prefix <> '' AND :ean <> '' AND :ean LIKE m.ean_prefix || '%')
    )
ORDER BY ean_prefix_matches DESC, similarity(lower(m.name), src.name) DESC
LIMIT :limit
SQL,
            ['manufacturerId' => $manufacturerId, 'ean' => $firstEan, 'limit' => $limit],
        );

        return array_map(BrandSuggestion::fromDatabaseRow(...), $rows);
    }

    private static function pendingSelect(): string
    {
        // The artists in order - their ids are part of the record version (PuzzleRecordVersion)
        $artists = PuzzleArtists::sql('p.id');
        $toldApart = GetPuzzleBoxAnswers::sqlToldApart('p.id', 'other.id');

        return <<<SQL
SELECT
    p.id AS puzzle_id,
    {$artists} AS artists,
    p.name AS puzzle_name,
    p.name_language,
    p.alternative_names,
    p.pieces_count,
    p.image,
    p.ean,
    p.identification_number,
    p.ean_absent_confirmed_at IS NOT NULL AS ean_absent,
    p.approved,
    m.id AS manufacturer_id,
    m.name AS manufacturer_name,
    m.approved AS manufacturer_approved,
    (SELECT COUNT(*) FROM puzzle mp WHERE mp.manufacturer_id = m.id) AS manufacturer_puzzles_count,
    adder.id AS added_by_id,
    adder.name AS added_by_name,
    adder.code AS added_by_code,
    p.added_at,
    COALESCE(ps.solved_times_count, 0) AS solved_times,
    (p.ean IS NOT NULL AND EXISTS (
        SELECT 1 FROM puzzle other WHERE other.ean = p.ean AND other.id <> p.id AND NOT {$toldApart}
    )) AS has_same_ean_puzzle,
    EXISTS (
        SELECT 1 FROM puzzle_merge_request mr
        WHERE mr.status = 'pending'
            AND (mr.source_puzzle_id = p.id OR jsonb_exists(mr.reported_duplicate_puzzle_ids::jsonb, p.id::text))
    ) AS in_pending_merge_request
FROM puzzle p
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player adder ON adder.id = p.added_by_user_id
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id

SQL;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
