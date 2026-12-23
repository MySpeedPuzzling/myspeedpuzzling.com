<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ModerationBrandOption;
use SpeedPuzzling\Web\Results\PuzzleMergeRequestOverview;
use SpeedPuzzling\Web\Value\ModerationBrandFilter;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetPuzzleMergeRequests
{
    /** Requests on one page of the moderators' list; null page = every request */
    public const int PAGE_SIZE = 50;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{pending: int, approved: int, rejected: int, outdated: int}
     */
    public function countByStatus(null|ModerationBrandFilter $filter = null): array
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        $parameters = ['now' => $this->clock->now()->format('Y-m-d H:i:s')];
        $brandCondition = self::brandCondition($filter, $parameters);
        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE pmr.status = 'pending') as pending,
    COUNT(*) FILTER (WHERE pmr.status IN ('approved', 'reverted')) as approved,
    COUNT(*) FILTER (WHERE pmr.status = 'rejected') as rejected,
    COUNT(*) FILTER (WHERE pmr.status = 'outdated') as outdated
FROM puzzle_merge_request pmr
WHERE {$noSecretPuzzle}
    {$brandCondition}
SQL;

        $row = $this->database->fetchAssociative($query, $parameters);

        if ($row === false) {
            return ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'outdated' => 0];
        }

        /** @var int $pending */
        $pending = $row['pending'];
        /** @var int $approved */
        $approved = $row['approved'];
        /** @var int $rejected */
        $rejected = $row['rejected'];
        /** @var int $outdated */
        $outdated = $row['outdated'];

        return [
            'pending' => $pending,
            'approved' => $approved,
            'rejected' => $rejected,
            'outdated' => $outdated,
        ];
    }

    /**
     * @return array<PuzzleMergeRequestOverview>
     */
    public function allPending(null|int $page = null, null|ModerationBrandFilter $filter = null): array
    {
        return $this->byStatus([PuzzleReportStatus::Pending], 'pmr.submitted_at DESC', $page, $filter);
    }

    /**
     * Approved merges - the reverted ones too, marked (PuzzleReportStatus::Reverted).
     *
     * @return array<PuzzleMergeRequestOverview>
     */
    public function allApproved(null|int $page = null, null|ModerationBrandFilter $filter = null): array
    {
        return $this->byStatus([PuzzleReportStatus::Approved, PuzzleReportStatus::Reverted], 'pmr.reviewed_at DESC', $page, $filter);
    }

    /**
     * @return array<PuzzleMergeRequestOverview>
     */
    public function allRejected(null|int $page = null, null|ModerationBrandFilter $filter = null): array
    {
        return $this->byStatus([PuzzleReportStatus::Rejected], 'pmr.reviewed_at DESC', $page, $filter);
    }

    /**
     * Closed without a review - nothing was left to merge (PuzzleReportStatus::Outdated).
     *
     * @return array<PuzzleMergeRequestOverview>
     */
    public function allOutdated(null|int $page = null, null|ModerationBrandFilter $filter = null): array
    {
        return $this->byStatus([PuzzleReportStatus::Outdated], 'pmr.reviewed_at DESC', $page, $filter);
    }

    /**
     * The brand filter's choices: the brands of the puzzles in the tab's requests, the most requests first, and the
     * selected one even with none left. A request over two brands counts for both.
     *
     * @param non-empty-list<PuzzleReportStatus> $statuses
     *
     * @return list<ModerationBrandOption>
     */
    public function brands(array $statuses, ModerationBrandFilter $filter): array
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        $puzzleIds = self::sqlPuzzleIds();

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH listed AS (
    SELECT p.manufacturer_id, COUNT(DISTINCT pmr.id) AS items_count
    FROM puzzle_merge_request pmr
    CROSS JOIN LATERAL ({$puzzleIds}) AS request_puzzle (id)
    JOIN puzzle p ON p.id = request_puzzle.id
    WHERE pmr.status IN (:statuses)
        AND {$noSecretPuzzle}
    GROUP BY p.manufacturer_id
)
SELECT m.id AS manufacturer_id, m.name AS manufacturer_name, m.logo AS manufacturer_logo, COALESCE(listed.items_count, 0) AS items_count
FROM manufacturer m
LEFT JOIN listed ON listed.manufacturer_id = m.id
WHERE listed.manufacturer_id IS NOT NULL OR m.id = CAST(:selectedBrandId AS uuid)
ORDER BY items_count DESC, m.name, m.id
SQL,
            [
                'statuses' => array_map(static fn (PuzzleReportStatus $status): string => $status->value, $statuses),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'selectedBrandId' => $filter->brandId,
            ],
            ['statuses' => ArrayParameterType::STRING],
        );

        return array_map(ModerationBrandOption::fromDatabaseRow(...), $rows);
    }

    /**
     * Any puzzle of the request is of the brand: a pending one has no survivor yet, and a merged puzzle is gone.
     *
     * @param array<string, mixed> $parameters
     */
    private static function brandCondition(null|ModerationBrandFilter $filter, array &$parameters): string
    {
        if ($filter === null || $filter->brandId === null) {
            return '';
        }

        $parameters['filterBrandId'] = $filter->brandId;
        $puzzleIds = self::sqlPuzzleIds();

        return <<<SQL
AND EXISTS (
        SELECT 1
        FROM ({$puzzleIds}) AS request_puzzle (id)
        JOIN puzzle brand_p ON brand_p.id = request_puzzle.id
        WHERE brand_p.manufacturer_id = :filterBrandId
    )
SQL;
    }

    /**
     * The ids of every puzzle of the request `pmr`: the reported ones and the one it was merged into.
     */
    private static function sqlPuzzleIds(): string
    {
        return <<<SQL
SELECT pmr.source_puzzle_id
UNION SELECT pmr.survivor_puzzle_id
UNION SELECT CAST(jsonb_array_elements_text(pmr.reported_duplicate_puzzle_ids::jsonb) AS uuid)
SQL;
    }

    /**
     * The puzzles a merge request reports, lower-case ids - what its approval may keep (the survivor) and merge. Null
     * when there is no such request.
     *
     * @return null|list<string>
     */
    public function reportedPuzzleIdsOf(string $id): null|array
    {
        $reported = $this->database->fetchOne(
            'SELECT reported_duplicate_puzzle_ids FROM puzzle_merge_request WHERE id = :id',
            ['id' => $id],
        );

        if (is_string($reported) === false) {
            return null;
        }

        $puzzleIds = json_decode($reported, true);

        return is_array($puzzleIds) ? array_values(array_map(strtolower(...), array_filter($puzzleIds, is_string(...)))) : [];
    }

    public function byId(string $id): null|PuzzleMergeRequestOverview
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        $query = <<<SQL
SELECT
    pmr.id,
    pmr.status,
    pmr.submitted_at,
    pmr.reviewed_at,
    pmr.rejection_reason,
    pmr.reported_duplicate_puzzle_ids,
    pmr.survivor_puzzle_id,
    pmr.merged_puzzle_ids,
    pmr.reported_name_languages,
    pmr.outdated_reason,
    pmr.outdated_by_merge_request_id,
    pmr.source_puzzle_name as stored_source_puzzle_name,
    source_p.id as source_puzzle_id,
    source_p.name as source_puzzle_name,
    source_p.pieces_count as source_puzzle_pieces_count,
    CASE WHEN source_p.hide_image_until IS NOT NULL AND source_p.hide_image_until > :now::timestamp THEN NULL ELSE source_p.image END AS source_puzzle_image,
    CASE WHEN source_p.hide_image_until IS NOT NULL AND source_p.hide_image_until > :now::timestamp THEN NULL ELSE source_p.image_ratio END AS source_puzzle_image_ratio,
    source_m.name as source_puzzle_manufacturer_name,
    survivor_p.name as survivor_puzzle_name,
    survivor_p.pieces_count as survivor_puzzle_pieces_count,
    CASE WHEN survivor_p.hide_image_until IS NOT NULL AND survivor_p.hide_image_until > :now::timestamp THEN NULL ELSE survivor_p.image END AS survivor_puzzle_image,
    CASE WHEN survivor_p.hide_image_until IS NOT NULL AND survivor_p.hide_image_until > :now::timestamp THEN NULL ELSE survivor_p.image_ratio END AS survivor_puzzle_image_ratio,
    survivor_m.name as survivor_puzzle_manufacturer_name,
    reporter.id as reporter_id,
    reporter.name as reporter_name,
    reporter.code as reporter_code,
    reviewer.id as reviewer_id,
    reviewer.name as reviewer_name,
    pmr.reverted_at,
    reverter.name as reverter_name,
    -- How many puzzles the audited merge deleted (null = merged before the audit existed) - what a revert can undo
    (
        SELECT jsonb_array_length(a.snapshot_before::jsonb -> 'mergedPuzzles')
        FROM puzzle_merge_audit a
        WHERE a.merge_request_id = pmr.id
        ORDER BY a.performed_at DESC
        LIMIT 1
    ) AS audited_merged_count
FROM puzzle_merge_request pmr
LEFT JOIN puzzle source_p ON source_p.id = pmr.source_puzzle_id
LEFT JOIN manufacturer source_m ON source_m.id = source_p.manufacturer_id
LEFT JOIN puzzle survivor_p ON survivor_p.id = pmr.survivor_puzzle_id
LEFT JOIN manufacturer survivor_m ON survivor_m.id = survivor_p.manufacturer_id
LEFT JOIN player reporter ON reporter.id = pmr.reporter_id
LEFT JOIN player reviewer ON reviewer.id = pmr.reviewed_by_id
LEFT JOIN player reverter ON reverter.id = pmr.reverted_by_id
WHERE pmr.id = :id
    AND {$noSecretPuzzle}
SQL;

        $row = $this->database->fetchAssociative($query, [
            'id' => $id,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        if ($row === false) {
            return null;
        }

        return PuzzleMergeRequestOverview::fromDatabaseRow($row);
    }

    /**
     * @param non-empty-list<PuzzleReportStatus> $statuses
     * @return array<PuzzleMergeRequestOverview>
     */
    private function byStatus(array $statuses, string $orderBy, null|int $page = null, null|ModerationBrandFilter $filter = null): array
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        $parameters = [
            'statuses' => array_map(static fn (PuzzleReportStatus $status): string => $status->value, $statuses),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];
        $brandCondition = self::brandCondition($filter, $parameters);
        $limit = '';

        if ($page !== null) {
            $limit = 'LIMIT :limit OFFSET :offset';
            $parameters['limit'] = self::PAGE_SIZE;
            $parameters['offset'] = (max(1, $page) - 1) * self::PAGE_SIZE;
        }

        $query = <<<SQL
SELECT
    pmr.id,
    pmr.status,
    pmr.submitted_at,
    pmr.reviewed_at,
    pmr.rejection_reason,
    pmr.reported_duplicate_puzzle_ids,
    pmr.survivor_puzzle_id,
    pmr.merged_puzzle_ids,
    pmr.outdated_reason,
    pmr.outdated_by_merge_request_id,
    pmr.source_puzzle_name as stored_source_puzzle_name,
    source_p.id as source_puzzle_id,
    source_p.name as source_puzzle_name,
    source_p.pieces_count as source_puzzle_pieces_count,
    CASE WHEN source_p.hide_image_until IS NOT NULL AND source_p.hide_image_until > :now::timestamp THEN NULL ELSE source_p.image END AS source_puzzle_image,
    CASE WHEN source_p.hide_image_until IS NOT NULL AND source_p.hide_image_until > :now::timestamp THEN NULL ELSE source_p.image_ratio END AS source_puzzle_image_ratio,
    source_m.name as source_puzzle_manufacturer_name,
    survivor_p.name as survivor_puzzle_name,
    survivor_p.pieces_count as survivor_puzzle_pieces_count,
    CASE WHEN survivor_p.hide_image_until IS NOT NULL AND survivor_p.hide_image_until > :now::timestamp THEN NULL ELSE survivor_p.image END AS survivor_puzzle_image,
    CASE WHEN survivor_p.hide_image_until IS NOT NULL AND survivor_p.hide_image_until > :now::timestamp THEN NULL ELSE survivor_p.image_ratio END AS survivor_puzzle_image_ratio,
    survivor_m.name as survivor_puzzle_manufacturer_name,
    reporter.id as reporter_id,
    reporter.name as reporter_name,
    reporter.code as reporter_code,
    reviewer.id as reviewer_id,
    reviewer.name as reviewer_name
FROM puzzle_merge_request pmr
LEFT JOIN puzzle source_p ON source_p.id = pmr.source_puzzle_id
LEFT JOIN manufacturer source_m ON source_m.id = source_p.manufacturer_id
LEFT JOIN puzzle survivor_p ON survivor_p.id = pmr.survivor_puzzle_id
LEFT JOIN manufacturer survivor_m ON survivor_m.id = survivor_p.manufacturer_id
LEFT JOIN player reporter ON reporter.id = pmr.reporter_id
LEFT JOIN player reviewer ON reviewer.id = pmr.reviewed_by_id
WHERE pmr.status IN (:statuses)
    AND {$noSecretPuzzle}
    {$brandCondition}
ORDER BY {$orderBy}, pmr.id
{$limit}
SQL;

        $rows = $this->database->fetchAllAssociative($query, $parameters, [
            'statuses' => ArrayParameterType::STRING,
        ]);

        return array_map(
            static fn(array $row): PuzzleMergeRequestOverview => PuzzleMergeRequestOverview::fromDatabaseRow($row),
            $rows,
        );
    }

    /**
     * A merge request is out of the queue while any puzzle in it is a secret competition puzzle (PuzzleSecrecy) - it
     * cannot be merged before the reveal anyway.
     */
    public static function sqlNoSecretPuzzle(): string
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('secret_p');

        return <<<SQL
NOT EXISTS (
    SELECT 1 FROM puzzle secret_p
    WHERE (
        secret_p.id = pmr.source_puzzle_id
        OR secret_p.id::text IN (SELECT jsonb_array_elements_text(pmr.reported_duplicate_puzzle_ids::jsonb))
    )
        AND NOT {$notSecret}
)
SQL;
    }
}
