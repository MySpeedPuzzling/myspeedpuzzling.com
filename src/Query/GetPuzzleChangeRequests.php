<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ModerationBrandOption;
use SpeedPuzzling\Web\Results\PuzzleChangeRequestOverview;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestFilter;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetPuzzleChangeRequests
{
    /** Requests on one page of the moderators' list; null page = every request */
    public const int PAGE_SIZE = 50;

    // What the picture review shows: a new picture, or a box picture called wrong
    private const string SQL_ABOUT_A_PICTURE = '(pcr.proposed_image IS NOT NULL OR pcr.wrong_box_picture IS NOT NULL)';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    private static function offsetOf(null|int $page): int
    {
        return $page === null ? 0 : (max(1, $page) - 1) * self::PAGE_SIZE;
    }

    /**
     * @return array{pending: int, approved: int, rejected: int, outdated: int}
     */
    public function countByStatus(bool $includeSecret = false, null|PuzzleChangeRequestFilter $filter = null): array
    {
        // A secret competition puzzle is in the moderators' counts only after its reveal; admins, who may correct it,
        // count it (PuzzleSecrecy)
        $notSecret = $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p');
        $parameters = ['now' => $this->clock->now()->format('Y-m-d H:i:s')];
        $filterCondition = self::filterCondition($filter, $parameters);
        $decidable = self::sqlDecidableNow('pcr', 'p');
        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE pcr.status = 'pending' AND {$decidable}) as pending,
    COUNT(*) FILTER (WHERE pcr.status = 'approved') as approved,
    COUNT(*) FILTER (WHERE pcr.status = 'rejected') as rejected,
    COUNT(*) FILTER (WHERE pcr.status = 'outdated') as outdated
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
WHERE {$notSecret}
    {$filterCondition}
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
     * @return list<PuzzleChangeRequestOverview>
     */
    public function allPending(bool $includeSecret = false, null|PuzzleChangeRequestFilter $filter = null, null|int $page = null): array
    {
        return $this->byStatus(PuzzleReportStatus::Pending, 'pcr.submitted_at DESC', $includeSecret, $filter, limit: $page === null ? null : self::PAGE_SIZE, offset: self::offsetOf($page));
    }

    /**
     * The changes waiting for any of the puzzles, newest first - for the review of a merge of them.
     *
     * @param list<string> $puzzleIds
     *
     * @return list<PuzzleChangeRequestOverview>
     */
    public function pendingOfPuzzles(array $puzzleIds, bool $includeSecret = false): array
    {
        return $puzzleIds === [] ? [] : $this->byStatus(PuzzleReportStatus::Pending, 'pcr.submitted_at DESC', $includeSecret, puzzleIds: $puzzleIds);
    }

    /**
     * @return list<PuzzleChangeRequestOverview>
     */
    public function allApproved(bool $includeSecret = false, null|PuzzleChangeRequestFilter $filter = null, null|int $page = null): array
    {
        return $this->byStatus(PuzzleReportStatus::Approved, 'pcr.reviewed_at DESC', $includeSecret, $filter, limit: $page === null ? null : self::PAGE_SIZE, offset: self::offsetOf($page));
    }

    /**
     * @return list<PuzzleChangeRequestOverview>
     */
    public function allRejected(bool $includeSecret = false, null|PuzzleChangeRequestFilter $filter = null, null|int $page = null): array
    {
        return $this->byStatus(PuzzleReportStatus::Rejected, 'pcr.reviewed_at DESC', $includeSecret, $filter, limit: $page === null ? null : self::PAGE_SIZE, offset: self::offsetOf($page));
    }

    /**
     * Closed without a review - the puzzle had every proposed value already (PuzzleReportStatus::Outdated).
     *
     * @return list<PuzzleChangeRequestOverview>
     */
    public function allOutdated(bool $includeSecret = false, null|PuzzleChangeRequestFilter $filter = null, null|int $page = null): array
    {
        return $this->byStatus(PuzzleReportStatus::Outdated, 'pcr.reviewed_at DESC', $includeSecret, $filter, limit: $page === null ? null : self::PAGE_SIZE, offset: self::offsetOf($page));
    }

    /**
     * Pending proposals of a new picture, and box pictures called wrong, for the picture review (docs/features/puzzle-approvals.md "Picture
     * proposals"), the pipeline's surest first: highest confidence first, proposals without one last, then by filing.
     *
     * @return list<PuzzleChangeRequestOverview>
     */
    public function pendingPictureProposals(
        PuzzleChangeRequestFilter $filter,
        int $limit,
        int $offset,
        bool $includeSecret = false,
    ): array {
        return $this->byStatus(
            PuzzleReportStatus::Pending,
            'pcr.confidence DESC NULLS LAST, pcr.submitted_at, pcr.id',
            $includeSecret,
            $filter,
            onlyWithProposedImage: true,
            limit: $limit,
            offset: $offset,
        );
    }

    /**
     * Which of the puzzles have more than one picture waiting - a card of the picture review says so.
     *
     * @param list<string> $puzzleIds
     *
     * @return list<string>
     */
    public function withSeveralPictures(array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT puzzle_id
FROM puzzle_change_request
WHERE puzzle_id IN (:puzzleIds)
    AND status = 'pending'
    AND proposed_image IS NOT NULL
GROUP BY puzzle_id
HAVING COUNT(*) > 1
SQL,
            ['puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        );

        return array_values(array_filter($ids, is_string(...)));
    }

    public function countPendingPictureProposals(PuzzleChangeRequestFilter $filter, bool $includeSecret = false): int
    {
        $notSecret = $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p');
        $parameters = ['now' => $this->clock->now()->format('Y-m-d H:i:s')];
        $filterCondition = self::filterCondition($filter, $parameters);
        $decidable = self::sqlDecidableNow('pcr', 'p');
        $aboutAPicture = self::SQL_ABOUT_A_PICTURE;

        $count = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(*)
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
WHERE pcr.status = 'pending'
    AND {$aboutAPicture}
    AND {$notSecret}
    AND {$decidable}
    {$filterCondition}
SQL,
            $parameters,
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Every tag a change request carries (e.g. "artwork_crop") - the queue's tag filter offers them.
     *
     * @return list<string>
     */
    public function knownTags(): array
    {
        $tags = $this->database->fetchFirstColumn(<<<SQL
SELECT DISTINCT tag
FROM puzzle_change_request pcr, jsonb_array_elements_text(pcr.tags) AS tag
WHERE pcr.tags IS NOT NULL
ORDER BY tag
SQL);

        return array_values(array_filter($tags, is_string(...)));
    }

    /**
     * The brand filter's choices: the brands of the puzzles the tab lists under the other filters, the most requests
     * first, and the selected one even with none left. Secret competition puzzles count for admins only, like the list.
     *
     * @return list<ModerationBrandOption>
     */
    public function brands(
        PuzzleReportStatus $status,
        PuzzleChangeRequestFilter $filter,
        bool $includeSecret = false,
        bool $onlyWithProposedImage = false,
    ): array {
        $notSecret = $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p');
        $parameters = [
            'status' => $status->value,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];
        $filterCondition = self::filterCondition(new PuzzleChangeRequestFilter($filter->source, $filter->tag), $parameters);
        $imageCondition = $onlyWithProposedImage ? 'AND ' . self::SQL_ABOUT_A_PICTURE : '';
        $decidable = $status === PuzzleReportStatus::Pending ? self::sqlDecidableNow('pcr', 'p') : 'true';

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH listed AS (
    SELECT p.manufacturer_id, COUNT(*) AS items_count
    FROM puzzle_change_request pcr
    JOIN puzzle p ON p.id = pcr.puzzle_id
    WHERE pcr.status = :status
        AND {$notSecret}
        AND {$decidable}
        {$filterCondition}
        {$imageCondition}
    GROUP BY p.manufacturer_id
)
SELECT m.id AS manufacturer_id, m.name AS manufacturer_name, m.logo AS manufacturer_logo, COALESCE(listed.items_count, 0) AS items_count
FROM manufacturer m
LEFT JOIN listed ON listed.manufacturer_id = m.id
WHERE listed.manufacturer_id IS NOT NULL OR m.id = CAST(:selectedBrandId AS uuid)
ORDER BY items_count DESC, m.name, m.id
SQL,
            $parameters + ['selectedBrandId' => $filter->brandId],
        );

        return array_map(ModerationBrandOption::fromDatabaseRow(...), $rows);
    }

    /**
     * Whether a waiting request can be decided as it was meant: a picture of the box of a puzzle hidden since then cannot
     * go where it belongs, and one called wrong is not shown to anybody, so the queue and its counts leave it out until the puzzle is shown (docs/features/puzzle-pictures.md
     * "What players do"). Uses :now.
     */
    public static function sqlDecidableNow(string $requestAlias, string $puzzleAlias): string
    {
        return "(({$requestAlias}.proposed_image_place IS DISTINCT FROM 'box' AND {$requestAlias}.wrong_box_picture IS NULL) OR NOT " . PuzzleArtists::sqlHidden($puzzleAlias) . ')';
    }

    /**
     * The queue's filters as SQL conditions (starting with AND), their values added to $parameters.
     *
     * @param array<string, mixed> $parameters
     */
    private static function filterCondition(null|PuzzleChangeRequestFilter $filter, array &$parameters): string
    {
        if ($filter === null) {
            return '';
        }

        $conditions = [];

        if ($filter->source !== null) {
            // A row of the release before the column existed was filed by a player (PuzzleChangeRequestSource)
            $conditions[] = "COALESCE(pcr.source, 'player') = :filterSource";
            $parameters['filterSource'] = $filter->source->value;
        }

        if ($filter->tag !== null) {
            $conditions[] = 'pcr.tags @> CAST(:filterTag AS jsonb)';
            $parameters['filterTag'] = json_encode([$filter->tag], JSON_THROW_ON_ERROR);
        }

        if ($filter->brandId !== null) {
            // The puzzle's brand as the list shows it - not the one a request proposes
            $conditions[] = 'p.manufacturer_id = :filterBrandId';
            $parameters['filterBrandId'] = $filter->brandId;
        }

        return $conditions !== [] ? 'AND ' . implode(' AND ', $conditions) : '';
    }

    /**
     * The puzzle a change request is about - what its approval locks (ApprovePuzzleChangeRequest). Null when there is
     * no such request.
     */
    public function puzzleIdOf(string $id): null|string
    {
        $puzzleId = $this->database->fetchOne(
            'SELECT puzzle_id FROM puzzle_change_request WHERE id = :id',
            ['id' => $id],
        );

        return is_string($puzzleId) ? $puzzleId : null;
    }

    /**
     * The approval of a change request as the decision log recorded it - its details (PuzzleChangeRequestOutcome) and
     * the reviewer's note. Null when it has no line there. Only for a request read through byId(), which already keeps
     * a secret competition puzzle from whoever may not see it.
     *
     * @return null|array{details: null|array<mixed>, note: null|string}
     */
    public function approvalDecision(PuzzleChangeRequestOverview $changeRequest): null|array
    {
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT details, note
FROM puzzle_moderation_decision
-- By the puzzle too: its column is indexed, the change request's is not
WHERE puzzle_id = :puzzleId AND change_request_id = :id AND action = 'change_request_approved'
ORDER BY decided_at DESC
LIMIT 1
SQL,
            ['puzzleId' => $changeRequest->puzzleId, 'id' => $changeRequest->id],
        );

        if ($row === false) {
            return null;
        }

        $details = is_string($row['details']) ? json_decode($row['details'], true) : null;

        return [
            'details' => is_array($details) ? $details : null,
            'note' => is_string($row['note']) && trim($row['note']) !== '' ? $row['note'] : null,
        ];
    }

    public function byId(string $id, bool $includeSecret = false): null|PuzzleChangeRequestOverview
    {
        // Admins correct a secret competition puzzle before its reveal; moderators never see it (PuzzleSecrecy)
        $notSecret = $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p');
        // The puzzle's artists in order - their ids are part of the record version (PuzzleRecordVersion)
        $artists = PuzzleArtists::sql('p.id');
        // The proposal's artists with their names of now (an artist deleted since by its name then)
        $proposedArtists = ChangeRequestArtists::sql('pcr.proposed_artists');
        $originalArtists = ChangeRequestArtists::sql('pcr.original_artists');
        // The picture beside the main one, and whether the puzzle may have one now (docs/features/puzzle-pictures.md)
        $boxPicture = GetPuzzlePictures::sqlBoxPicture('p');
        $hidden = PuzzleArtists::sqlHidden('p');
        $query = <<<SQL
SELECT
    pcr.id,
    pcr.status,
    pcr.submitted_at,
    pcr.reviewed_at,
    pcr.rejection_reason,
    pcr.outdated_reason,
    pcr.merged_from_puzzle_id,
    pcr.proposed_name,
    pcr.proposed_pieces_count,
    pcr.proposed_ean,
    pcr.proposed_identification_number,
    pcr.proposed_image,
    pcr.proposed_image_place,
    pcr.wrong_box_picture IS NOT NULL AS says_box_picture_wrong,
    pcr.proposed_alternative_names,
    pcr.proposed_name_language,
    pcr.proposed_ean_absent,
    pcr.original_ean_absent,
    pcr.created_manufacturer_name,
    pcr.original_name,
    pcr.original_pieces_count,
    pcr.original_ean,
    pcr.original_identification_number,
    pcr.original_image,
    pcr.original_alternative_names,
    pcr.original_name_language,
    pcr.source,
    pcr.tags,
    pcr.confidence,
    pcr.model_version,
    pcr.source_image_fingerprint,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.name_language as puzzle_name_language,
    p.pieces_count as puzzle_pieces_count,
    p.alternative_names as puzzle_alternative_names,
    p.manufacturer_id as puzzle_manufacturer_id,
    p.ean as puzzle_ean,
    p.identification_number as puzzle_identification_number,
    p.ean_absent_confirmed_at IS NOT NULL AS puzzle_ean_absent,
    {$artists} AS puzzle_artists,
    {$proposedArtists} AS proposed_artists,
    {$originalArtists} AS original_artists,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    p.image AS puzzle_record_image,
    {$boxPicture} AS puzzle_box_picture,
    {$hidden} AS puzzle_hidden,
    pm.name as puzzle_manufacturer_name,
    reporter.id as reporter_id,
    reporter.name as reporter_name,
    reporter.code as reporter_code,
    reviewer.id as reviewer_id,
    reviewer.name as reviewer_name,
    proposed_m.id as proposed_manufacturer_id,
    proposed_m.name as proposed_manufacturer_name,
    original_m.id as original_manufacturer_id,
    original_m.name as original_manufacturer_name,
    p.added_at as puzzle_added_at,
    added_by.id as puzzle_added_by_id,
    added_by.name as puzzle_added_by_name,
    added_by.code as puzzle_added_by_code,
    COALESCE(statistics.solved_times_count, 0) AS puzzle_results
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
LEFT JOIN manufacturer pm ON pm.id = p.manufacturer_id
JOIN player reporter ON reporter.id = pcr.reporter_id
LEFT JOIN player reviewer ON reviewer.id = pcr.reviewed_by_id
LEFT JOIN manufacturer proposed_m ON proposed_m.id = pcr.proposed_manufacturer_id
LEFT JOIN manufacturer original_m ON original_m.id = pcr.original_manufacturer_id
LEFT JOIN player added_by ON added_by.id = p.added_by_user_id
LEFT JOIN puzzle_statistics statistics ON statistics.puzzle_id = p.id
WHERE pcr.id = :id
    AND {$notSecret}
SQL;

        $row = $this->database->fetchAssociative($query, [
            'id' => $id,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        if ($row === false) {
            return null;
        }

        return PuzzleChangeRequestOverview::fromDatabaseRow($row);
    }

    /**
     * @param null|list<string> $puzzleIds only the requests of these puzzles
     *
     * @return list<PuzzleChangeRequestOverview>
     */
    private function byStatus(
        PuzzleReportStatus $status,
        string $orderBy,
        bool $includeSecret = false,
        null|PuzzleChangeRequestFilter $filter = null,
        bool $onlyWithProposedImage = false,
        null|int $limit = null,
        int $offset = 0,
        null|array $puzzleIds = null,
    ): array {
        // Admins correct a secret competition puzzle before its reveal; moderators never see it (PuzzleSecrecy)
        $notSecret = $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p');
        $parameters = [
            'status' => $status->value,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];
        $filterCondition = self::filterCondition($filter, $parameters);
        $imageCondition = $onlyWithProposedImage ? 'AND ' . self::SQL_ABOUT_A_PICTURE : '';
        $puzzleCondition = '';
        // The queue only: beside a merge or another suggestion of the puzzle it is shown
        $decidable = $status === PuzzleReportStatus::Pending && $puzzleIds === null ? self::sqlDecidableNow('pcr', 'p') : 'true';

        if ($puzzleIds !== null) {
            $puzzleCondition = 'AND pcr.puzzle_id IN (:puzzleIds)';
            $parameters['puzzleIds'] = $puzzleIds;
        }

        // The puzzle's artists in order - their ids are part of the record version (PuzzleRecordVersion)
        $artists = PuzzleArtists::sql('p.id');
        // The proposal's artists with their names of now (an artist deleted since by its name then)
        $proposedArtists = ChangeRequestArtists::sql('pcr.proposed_artists');
        $originalArtists = ChangeRequestArtists::sql('pcr.original_artists');
        // The picture beside the main one, and whether the puzzle may have one now (docs/features/puzzle-pictures.md)
        $boxPicture = GetPuzzlePictures::sqlBoxPicture('p');
        $hidden = PuzzleArtists::sqlHidden('p');
        $page = '';

        if ($limit !== null) {
            $page = 'LIMIT :limit OFFSET :offset';
            $parameters['limit'] = $limit;
            $parameters['offset'] = $offset;
        }

        $query = <<<SQL
SELECT
    pcr.id,
    pcr.status,
    pcr.submitted_at,
    pcr.reviewed_at,
    pcr.rejection_reason,
    pcr.outdated_reason,
    pcr.merged_from_puzzle_id,
    pcr.proposed_name,
    pcr.proposed_pieces_count,
    pcr.proposed_ean,
    pcr.proposed_identification_number,
    pcr.proposed_image,
    pcr.proposed_image_place,
    pcr.wrong_box_picture IS NOT NULL AS says_box_picture_wrong,
    pcr.proposed_alternative_names,
    pcr.proposed_name_language,
    pcr.proposed_ean_absent,
    pcr.original_ean_absent,
    pcr.created_manufacturer_name,
    pcr.original_name,
    pcr.original_pieces_count,
    pcr.original_ean,
    pcr.original_identification_number,
    pcr.original_image,
    pcr.original_alternative_names,
    pcr.original_name_language,
    pcr.source,
    pcr.tags,
    pcr.confidence,
    pcr.model_version,
    pcr.source_image_fingerprint,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.name_language as puzzle_name_language,
    p.pieces_count as puzzle_pieces_count,
    p.alternative_names as puzzle_alternative_names,
    p.manufacturer_id as puzzle_manufacturer_id,
    p.ean as puzzle_ean,
    p.identification_number as puzzle_identification_number,
    p.ean_absent_confirmed_at IS NOT NULL AS puzzle_ean_absent,
    {$artists} AS puzzle_artists,
    {$proposedArtists} AS proposed_artists,
    {$originalArtists} AS original_artists,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    p.image AS puzzle_record_image,
    {$boxPicture} AS puzzle_box_picture,
    {$hidden} AS puzzle_hidden,
    pm.name as puzzle_manufacturer_name,
    reporter.id as reporter_id,
    reporter.name as reporter_name,
    reporter.code as reporter_code,
    reviewer.id as reviewer_id,
    reviewer.name as reviewer_name,
    proposed_m.id as proposed_manufacturer_id,
    proposed_m.name as proposed_manufacturer_name,
    original_m.id as original_manufacturer_id,
    original_m.name as original_manufacturer_name
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
LEFT JOIN manufacturer pm ON pm.id = p.manufacturer_id
JOIN player reporter ON reporter.id = pcr.reporter_id
LEFT JOIN player reviewer ON reviewer.id = pcr.reviewed_by_id
LEFT JOIN manufacturer proposed_m ON proposed_m.id = pcr.proposed_manufacturer_id
LEFT JOIN manufacturer original_m ON original_m.id = pcr.original_manufacturer_id
WHERE pcr.status = :status
    AND {$notSecret}
    AND {$decidable}
    {$filterCondition}
    {$imageCondition}
    {$puzzleCondition}
ORDER BY {$orderBy}, pcr.id
{$page}
SQL;

        $rows = $this->database->fetchAllAssociative($query, $parameters, ['puzzleIds' => ArrayParameterType::STRING]);

        return array_map(
            static fn(array $row): PuzzleChangeRequestOverview => PuzzleChangeRequestOverview::fromDatabaseRow($row),
            $rows,
        );
    }
}
