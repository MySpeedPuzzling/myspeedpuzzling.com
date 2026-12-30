<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Results\AutocompletePuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzleTextSearch;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\PuzzleSearchList;
use SpeedPuzzling\Web\Value\PuzzleSearchListKind;
use SpeedPuzzling\Web\Value\PuzzleWordsInAnyOrder;

readonly final class SearchPuzzle
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<int> $difficultyTiers
     *
     * @throws ManufacturerNotFound
     */
    public function countByUserInput(
        null|string $brandId,
        null|string $search,
        PiecesRange $pieces,
        null|string $tag,
        array $difficultyTiers = [],
        null|PuzzleSearchList $list = null,
        null|string $listPlayerId = null,
        null|string $artistId = null,
        bool $startingView = false,
    ): int {
        if ($brandId !== null && Uuid::isValid($brandId) === false) {
            throw new ManufacturerNotFound();
        }

        [$difficultyJoin, $difficultyCondition, $ratedTiers] = self::difficultyFilter($difficultyTiers);

        [$listCondition, $listParams] = self::listFilter($list, $listPlayerId);

        [$tagCondition, $tagParams] = self::tagFilter($tag);

        [$artistCondition, $artistParams] = self::artistFilter($artistId);

        $textSearch = PuzzleTextSearch::fromUserInput($search);
        $textCondition = self::andCondition($textSearch->condition('puzzle'));
        $startingViewCondition = self::startingViewCondition($startingView);

        // One row per puzzle: every filter is a condition on puzzle or a semi-join, the difficulty join is 1:1
        $query = <<<SQL
SELECT
    COUNT(*) AS count
FROM puzzle
{$difficultyJoin}
WHERE
    (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (:brandId::uuid IS NULL OR manufacturer_id = :brandId)
    AND (:minPieces::int IS NULL OR pieces_count >= :minPieces)
    AND (:maxPieces::int IS NULL OR pieces_count <= :maxPieces)
    {$textCondition}
    {$tagCondition}
    {$artistCondition}
    {$difficultyCondition}
    {$listCondition}
    {$startingViewCondition}
SQL;

        $params = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ...$textSearch->parameters($this->clock->now()),
            'brandId' => $brandId,
            'minPieces' => $pieces->minPieces,
            'maxPieces' => $pieces->maxPieces,
            ...$tagParams,
            ...$artistParams,
        ];

        $types = [];

        if ($ratedTiers !== []) {
            $params['difficultyTiers'] = $ratedTiers;
            $types['difficultyTiers'] = ArrayParameterType::INTEGER;
        }

        $params = [...$params, ...$listParams];

        $count = $this->database
            ->executeQuery($query, $params, $types)
            ->fetchOne();
        assert(is_int($count));

        return $count;
    }

    /**
     * How many puzzles each of the texts finds under the same filters, in one statement - what a search that found nothing
     * tries next (PuzzleSearchFallback). `$inAnyOrder`: by its words in any order (PuzzleWordsInAnyOrder).
     *
     * @param non-empty-list<string> $texts
     * @param list<int> $difficultyTiers
     *
     * @return list<int>
     */
    public function countEach(
        array $texts,
        bool $inAnyOrder = false,
        null|string $brandId = null,
        null|PiecesRange $pieces = null,
        null|string $tag = null,
        array $difficultyTiers = [],
        null|PuzzleSearchList $list = null,
        null|string $listPlayerId = null,
        null|string $artistId = null,
    ): array {
        [$difficultyJoin, $difficultyCondition, $ratedTiers] = self::difficultyFilter($difficultyTiers);
        [$listCondition, $listParams] = self::listFilter($list, $listPlayerId);
        [$tagCondition, $tagParams] = self::tagFilter($tag);
        [$artistCondition, $artistParams] = self::artistFilter($artistId);

        $counts = [];
        $textParams = [];

        foreach ($texts as $index => $text) {
            $textSearch = self::textSearch($text, $inAnyOrder);
            // Every text binds its own patterns
            $textCondition = str_replace(':pts', ":text{$index}pts", $textSearch->condition('puzzle'));

            if ($textCondition === '') {
                $textCondition = 'FALSE';
            }

            foreach ($textSearch->parameters($this->clock->now()) as $name => $value) {
                $textParams["text{$index}{$name}"] = $value;
            }

            $counts[] = <<<SQL
(
    SELECT COUNT(*)
    FROM puzzle
    {$difficultyJoin}
    WHERE
        (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
        AND (:brandId::uuid IS NULL OR manufacturer_id = :brandId)
        AND (:minPieces::int IS NULL OR pieces_count >= :minPieces)
        AND (:maxPieces::int IS NULL OR pieces_count <= :maxPieces)
        AND {$textCondition}
        {$tagCondition}
        {$artistCondition}
        {$difficultyCondition}
        {$listCondition}
)
SQL;
        }

        /** @var list<int> $found */
        $found = $this->database->executeQuery('SELECT ' . implode(', ', $counts), [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'brandId' => $brandId,
            'minPieces' => $pieces?->minPieces,
            'maxPieces' => $pieces?->maxPieces,
            ...$textParams,
            ...$tagParams,
            ...$artistParams,
            ...($ratedTiers === [] ? [] : ['difficultyTiers' => $ratedTiers]),
            ...$listParams,
        ], ['difficultyTiers' => ArrayParameterType::INTEGER])->fetchNumeric();

        return $found;
    }

    /**
     * Which of these puzzles the filters leave, whatever was typed.
     *
     * @param list<string> $puzzleIds
     * @param list<int> $difficultyTiers
     *
     * @return list<string>
     */
    public function passingAmong(
        array $puzzleIds,
        null|string $brandId,
        PiecesRange $pieces,
        null|string $tag,
        array $difficultyTiers = [],
        null|PuzzleSearchList $list = null,
        null|string $listPlayerId = null,
        null|string $artistId = null,
    ): array {
        if ($puzzleIds === []) {
            return [];
        }

        [$difficultyJoin, $difficultyCondition, $ratedTiers] = self::difficultyFilter($difficultyTiers);
        [$listCondition, $listParams] = self::listFilter($list, $listPlayerId);
        [$tagCondition, $tagParams] = self::tagFilter($tag);
        [$artistCondition, $artistParams] = self::artistFilter($artistId);

        /** @var list<string> $passing */
        $passing = $this->database->executeQuery(<<<SQL
SELECT puzzle.id
FROM puzzle
{$difficultyJoin}
WHERE
    puzzle.id IN (:puzzleIds)
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (:brandId::uuid IS NULL OR manufacturer_id = :brandId)
    AND (:minPieces::int IS NULL OR pieces_count >= :minPieces)
    AND (:maxPieces::int IS NULL OR pieces_count <= :maxPieces)
    {$tagCondition}
    {$artistCondition}
    {$difficultyCondition}
    {$listCondition}
SQL, [
            'puzzleIds' => $puzzleIds,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'brandId' => $brandId,
            'minPieces' => $pieces->minPieces,
            'maxPieces' => $pieces->maxPieces,
            ...$tagParams,
            ...$artistParams,
            ...($ratedTiers === [] ? [] : ['difficultyTiers' => $ratedTiers]),
            ...$listParams,
        ], ['puzzleIds' => ArrayParameterType::STRING, 'difficultyTiers' => ArrayParameterType::INTEGER])->fetchFirstColumn();

        return $passing;
    }

    /**
     * @param list<int> $difficultyTiers
     *
     * @return list<PuzzleOverview>
     *
     * @throws ManufacturerNotFound
     */
    public function byUserInput(
        null|string $brandId,
        null|string $search,
        PiecesRange $pieces,
        null|string $tag,
        null|string $sortBy = null,
        int $offset = 0,
        int $limit = 20,
        array $difficultyTiers = [],
        null|PuzzleSearchList $list = null,
        null|string $listPlayerId = null,
        null|string $artistId = null,
        bool $startingView = false,
        bool $inAnyOrder = false,
    ): array {
        if ($brandId !== null && Uuid::isValid($brandId) === false) {
            throw new ManufacturerNotFound();
        }

        if (in_array($sortBy, PuzzleSearchCriteria::VALID_SORTS, true) === false) {
            $sortBy = 'most-solved';
        }

        [$difficultyJoin, $difficultyCondition, $ratedTiers] = self::difficultyFilter($difficultyTiers);

        [$listCondition, $listParams] = self::listFilter($list, $listPlayerId);

        [$tagCondition, $tagParams] = self::tagFilter($tag);

        [$artistCondition, $artistParams] = self::artistFilter($artistId);

        $textSearch = self::textSearch((string) $search, $inAnyOrder);
        $textCondition = self::andCondition($textSearch->condition('puzzle'));
        $matchScore = $textSearch->score('puzzle');
        $startingViewCondition = self::startingViewCondition($startingView);

        // Every other sort keeps the match as its tiebreak. The id comes last: the same brand sells several puzzles
        // under one name, and pages cut by LIMIT/OFFSET must order such ties the same way, or they repeat and skip
        $orderBy = match ($sortBy) {
            'best-match' => 'pb.match_score DESC, solved_times DESC, pb.puzzle_name, m.name, pb.puzzle_id',
            'least-solved' => 'solved_times ASC, pb.match_score DESC, pb.puzzle_name, m.name, pb.puzzle_id',
            'a-z' => 'pb.puzzle_name, pb.match_score DESC, m.name, pb.pieces_count, pb.puzzle_id',
            'z-a' => 'pb.puzzle_name DESC, pb.match_score DESC, m.name DESC, pb.pieces_count, pb.puzzle_id',
            'easiest' => 'pdi.difficulty_score ASC NULLS LAST, pb.match_score DESC, pb.puzzle_name, pb.puzzle_id',
            'hardest' => 'pdi.difficulty_score DESC NULLS LAST, pb.match_score DESC, pb.puzzle_name, pb.puzzle_id',
            default => 'solved_times DESC, pb.match_score DESC, pb.puzzle_name, m.name, pb.puzzle_id',
        };

        $query = <<<SQL
WITH puzzle_base AS (
    SELECT
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        puzzle.alternative_names AS puzzle_alternative_names,
        puzzle.pieces_count,
        puzzle.is_available,
        puzzle.approved AS puzzle_approved,
        puzzle.manufacturer_id,
        puzzle.ean AS puzzle_ean,
        puzzle.identification_number AS puzzle_identification_number,
        puzzle.hide_image_until,
        {$matchScore} AS match_score
    FROM puzzle
    {$difficultyJoin}
    WHERE
        (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
        AND (:brandId::uuid IS NULL OR manufacturer_id = :brandId)
        AND (:minPieces::int IS NULL OR pieces_count >= :minPieces)
        AND (:maxPieces::int IS NULL OR pieces_count <= :maxPieces)
        {$textCondition}
        {$tagCondition}
        {$artistCondition}
        {$difficultyCondition}
        {$listCondition}
        {$startingViewCondition}
)
SELECT
    pb.puzzle_id,
    pb.puzzle_name,
    pb.puzzle_image,
    pb.puzzle_image_ratio,
    pb.puzzle_alternative_names,
    pb.pieces_count,
    pb.is_available,
    pb.puzzle_approved,
    m.name AS manufacturer_name,
    m.id AS manufacturer_id,
    m.slug AS manufacturer_slug,
    pb.puzzle_ean,
    pb.puzzle_identification_number,
    pb.hide_image_until,
    COALESCE(ps.solved_times_count, 0) AS solved_times,
    ps.average_time_solo,
    ps.fastest_time_solo,
    NULLIF(ps.median_time_solo, ps.fastest_time_solo) AS usual_time_solo,
    ps.average_time_duo,
    ps.fastest_time_duo,
    ps.average_time_team,
    ps.fastest_time_team
FROM puzzle_base pb
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = pb.puzzle_id
LEFT JOIN puzzle_difficulty pdi ON pdi.puzzle_id = pb.puzzle_id
INNER JOIN manufacturer m ON pb.manufacturer_id = m.id
ORDER BY {$orderBy}
LIMIT :limit OFFSET :offset
SQL;

        $params = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ...$textSearch->parameters($this->clock->now()),
            'brandId' => $brandId,
            'limit' => $limit,
            'minPieces' => $pieces->minPieces,
            'maxPieces' => $pieces->maxPieces,
            'offset' => $offset,
            ...$tagParams,
            ...$artistParams,
        ];

        $types = [];

        if ($ratedTiers !== []) {
            $params['difficultyTiers'] = $ratedTiers;
            $types['difficultyTiers'] = ArrayParameterType::INTEGER;
        }

        $params = [...$params, ...$listParams];

        $data = $this->database
            ->executeQuery($query, $params, $types)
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
             *     manufacturer_name: string,
             *     manufacturer_id: string,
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

    /**
     * The puzzle database's starting view (no term, no filter - its All time list and that list's "Show more") follows
     * the popular view's hard rule (PopularPuzzleVisibility: unapproved, hidden until, picture hidden until, a hidden
     * round row - docs/features/puzzle-overview/popular-puzzles.md "Secret puzzles"). A search or a filter keeps the
     * site-wide search rule (hide_until only). Uses the statement's `:now`.
     */
    private static function startingViewCondition(bool $startingView): string
    {
        return $startingView ? 'AND ' . PopularPuzzleVisibility::sqlVisible('puzzle') : '';
    }

    private static function textSearch(string $search, bool $inAnyOrder): PuzzleTextSearch|PuzzleWordsInAnyOrder
    {
        return ($inAnyOrder ? PuzzleWordsInAnyOrder::fromUserInput($search) : null) ?? PuzzleTextSearch::fromUserInput($search);
    }

    private static function andCondition(string $condition): string
    {
        return $condition === '' ? '' : 'AND ' . $condition;
    }

    /**
     * Tiers plus PuzzleSearchCriteria::UNRATED_DIFFICULTY for puzzles without a tier yet
     * (no puzzle_difficulty row, or one with too little data for a tier).
     *
     * @param list<int> $difficultyTiers
     *
     * @return array{string, string, list<int>} join, condition, the real tiers to bind
     */
    private static function difficultyFilter(array $difficultyTiers): array
    {
        if ($difficultyTiers === []) {
            return ['', '', []];
        }

        $ratedTiers = array_values(array_filter(
            $difficultyTiers,
            static fn (int $tier): bool => $tier !== PuzzleSearchCriteria::UNRATED_DIFFICULTY,
        ));

        $conditions = [];

        if ($ratedTiers !== []) {
            $conditions[] = 'pd.difficulty_tier IN(:difficultyTiers)';
        }

        if (count($ratedTiers) !== count($difficultyTiers)) {
            $conditions[] = 'pd.difficulty_tier IS NULL';
        }

        return [
            'LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = puzzle.id',
            'AND (' . implode(' OR ', $conditions) . ')',
            $ratedTiers,
        ];
    }

    /**
     * The tag filter as a semi-join on puzzle.id, added only when a tag is chosen: it never adds rows, so the page
     * needs no DISTINCT ON and the count is a plain COUNT(*). A LEFT JOIN on tag_puzzle used to be there for every
     * search, and the DISTINCT it forced sorted every match by id before the real ORDER BY (a one-letter header
     * search: 40 → 18 ms). tag_puzzle_pkey (tag_id, puzzle_id) answers it. An event that is not public, or that still
     * keeps a puzzle secret, finds nothing by its tag (GetTags::sqlMayBeNamedOnPuzzle()).
     *
     * @return array{string, array<string, string>}
     */
    private static function tagFilter(null|string $tag): array
    {
        if ($tag === null) {
            return ['', []];
        }

        // A blank tag is not "no tag": it has always matched nothing, and it is no uuid to bind
        if ($tag === '' || $tag === '0') {
            return ['AND false', []];
        }

        $mayBeNamed = GetTags::sqlMayBeNamedOnPuzzle('tag', 'tp.puzzle_id');

        return [
            "AND puzzle.id IN (SELECT tp.puzzle_id FROM tag_puzzle tp INNER JOIN tag ON tag.id = tp.tag_id WHERE tp.tag_id = :tag AND {$mayBeNamed})",
            ['tag' => $tag],
        ];
    }

    /**
     * The artist filter (docs/features/artists/README.md "Filters") as a semi-join on puzzle.id, like the tag: a puzzle
     * has an artist once, so it never adds rows. A puzzle whose artists are hidden (PuzzleArtists::sqlHidden() - the
     * picture kept secret too, which the list itself shows) is never found through its artist. An id that is no UUID
     * matches nothing (the criteria drop it before; the API and other callers come here directly).
     *
     * @return array{string, array<string, string>}
     */
    private static function artistFilter(null|string $artistId): array
    {
        if ($artistId === null) {
            return ['', []];
        }

        if (Uuid::isValid($artistId) === false) {
            return ['AND false', []];
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        return [
            "AND puzzle.id IN (SELECT pa.puzzle_id FROM puzzle_artist pa WHERE pa.artist_id = :artistId) AND NOT {$hidden}",
            ['artistId' => strtolower($artistId)],
        ];
    }

    /**
     * "Only puzzles from my ..." as a semi-join on puzzle.id: it never adds rows, so
     * the page needs no DISTINCT ON and the count is a plain COUNT(*) - the page and
     * the count cannot disagree. Every kind is scoped to the viewer, which is what makes a
     * collection id of somebody else match nothing.
     *
     * "Solved" is a time of the player's own or one as a team member - the team
     * test is a jsonb containment so custom_pst_team_puzzlers_gin answers it, and
     * it names the player by the constant parameter (see GetUnsolvedPuzzles).
     * "Unsolved" = in any of my collections of own puzzles or borrowed by me, and not solved -
     * the definition of GetUserPuzzleStatuses.
     *
     * @return array{string, array<string, string>}
     */
    private static function listFilter(null|PuzzleSearchList $list, null|string $listPlayerId): array
    {
        if ($list === null) {
            return ['', []];
        }

        if ($listPlayerId === null) {
            throw new \LogicException('Filtering by a puzzle list needs the player whose list it is.');
        }

        $params = ['listPlayerId' => $listPlayerId];

        $borrowed = 'SELECT lp.puzzle_id FROM lent_puzzle lp WHERE lp.current_holder_player_id = :listPlayerId AND (lp.owner_player_id IS NULL OR lp.owner_player_id <> :listPlayerId)';
        $teamSolved = "pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:listPlayerId AS UUID)))";
        // Solved / unsolved: an unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('pst');
        // A picked collection is what its page lists - not what was finished on it (OpenCollectionItem)
        $open = OpenCollectionItem::condition('ci');
        // Only "unsolved" asks what the player owns - a collection picked by name shows what is in it, whatever its type
        $owned = OwnedCollectionItem::condition('ci');

        $subquery = match ($list->kind) {
            PuzzleSearchListKind::Library => 'SELECT ci.puzzle_id FROM collection_item ci WHERE ci.player_id = :listPlayerId AND ci.collection_id IS NULL',
            PuzzleSearchListKind::Collection => "SELECT ci.puzzle_id FROM collection_item ci WHERE ci.player_id = :listPlayerId AND ci.collection_id = :listCollectionId AND {$open}",
            PuzzleSearchListKind::Wishlist => 'SELECT wli.puzzle_id FROM wish_list_item wli WHERE wli.player_id = :listPlayerId',
            PuzzleSearchListKind::SellSwap => 'SELECT offered.puzzle_id FROM sell_swap_list_item ssli JOIN ' . OfferedPuzzle::pairs() . ' offered ON offered.listing_id = ssli.id WHERE ssli.player_id = :listPlayerId',
            PuzzleSearchListKind::Borrowed => $borrowed,
            PuzzleSearchListKind::Lent => 'SELECT lp.puzzle_id FROM lent_puzzle lp WHERE lp.owner_player_id = :listPlayerId',
            PuzzleSearchListKind::Solved => "SELECT pst.puzzle_id FROM puzzle_solving_time pst WHERE pst.player_id = :listPlayerId AND {$countsAsSolve}
                UNION ALL
                SELECT pst.puzzle_id FROM puzzle_solving_time pst WHERE {$teamSolved} AND {$countsAsSolve}",
            PuzzleSearchListKind::Unsolved => "SELECT owned.puzzle_id FROM (
                    SELECT ci.puzzle_id FROM collection_item ci WHERE ci.player_id = :listPlayerId AND {$owned}
                    UNION
                    {$borrowed}
                ) owned
                WHERE NOT EXISTS (
                    SELECT 1 FROM puzzle_solving_time pst
                    WHERE pst.puzzle_id = owned.puzzle_id
                      AND {$countsAsSolve}
                      AND (pst.player_id = :listPlayerId OR ({$teamSolved}))
                )",
        };

        if ($list->kind === PuzzleSearchListKind::Collection) {
            assert($list->collectionId !== null);
            $params['listCollectionId'] = $list->collectionId;
        }

        return ["AND puzzle.id IN ({$subquery})", $params];
    }

    /**
     * Every puzzle that carries the given barcode as one of its EANs, leading
     * zeros tolerated (barcode scanners and typed-in codes differ in exactly
     * that) - never a longer code containing it (PuzzleTextSearch).
     * Secret competition puzzles (hide_until in the future) are never returned;
     * an embargoed image (hide_image_until) comes back null. Always in the same
     * order, so the multiscan tray's auto-pick is deterministic.
     *
     * @return list<PuzzleOverview>
     */
    public function allByEan(string $ean): array
    {
        $textSearch = PuzzleTextSearch::fromUserInput($ean);
        $barcodeCondition = $textSearch->barcodeCondition('puzzle');

        if ($barcodeCondition === null) {
            return [];
        }


        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.pieces_count,
    puzzle.is_available,
    puzzle.approved AS puzzle_approved,
    puzzle.ean AS puzzle_ean,
    puzzle.identification_number AS puzzle_identification_number,
    puzzle.hide_image_until,
    manufacturer.id AS manufacturer_id,
    manufacturer.name AS manufacturer_name,
    COALESCE(ps.solved_times_count, 0) AS solved_times,
    ps.average_time_solo,
    ps.fastest_time_solo,
    NULLIF(ps.median_time_solo, ps.fastest_time_solo) AS usual_time_solo,
    ps.average_time_duo,
    ps.fastest_time_duo,
    ps.average_time_team,
    ps.fastest_time_team
FROM puzzle
INNER JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = puzzle.id
WHERE
    {$barcodeCondition}
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    -- A puzzle whose picture is still secret is not found by its codes either - they give the box away
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now::timestamp)
ORDER BY solved_times DESC, puzzle.name, manufacturer.name, puzzle.id
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                ...$textSearch->parameters($this->clock->now()),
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
             *     manufacturer_name: string,
             *     manufacturer_id: string,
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
        }, $rows);
    }

    /**
     * What the public byBrandId() list of a brand is built from, as a short string (~3-10 ms on Ravensburger's 6,000
     * puzzles, the list + options ~100 ms): a content hash of every column byBrandId() reads of every puzzle of the
     * brand, and how many of them are hidden (hide_until) and how many hide their picture (hide_image_until) at :now -
     * a reveal changes the list at that moment with no row written. Any puzzle added, edited, moved, approved,
     * merged away or deleted changes it. Not for the organisers' variant (round membership is not in it).
     * The brand picker's ETag (PuzzleByBrandAutocompleteController).
     */
    public function brandFingerprint(string $brandId): string
    {
        $row = $this->database->executeQuery(<<<'SQL'
SELECT
    COUNT(*)
    || ':' || COALESCE(SUM(hashtext(concat_ws('|', puzzle.id, puzzle.name, puzzle.alternative_names, puzzle.pieces_count, puzzle.approved, puzzle.image, puzzle.image_ratio, puzzle.ean, puzzle.identification_number, puzzle.hide_until, puzzle.hide_image_until))::bigint), 0)
    || ':' || COUNT(*) FILTER (WHERE puzzle.hide_until > :now::timestamp)
    || ':' || COUNT(*) FILTER (WHERE puzzle.hide_image_until > :now::timestamp)
FROM puzzle
WHERE puzzle.manufacturer_id = :manufacturerId
SQL, [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'manufacturerId' => $brandId,
        ])->fetchOne();

        return $brandId . ':' . (is_string($row) ? $row : '');
    }

    /**
     * The puzzle picker of one brand. Unapproved puzzles are listed, secret ones (hide_until in the future) never -
     * apart from the ones in rounds of $secretPuzzlesOfCompetitionId and the ones $secretPuzzlesAddedByPlayerId added that are in no round any more,
     * for an organiser adding puzzles to a round.
     *
     * @return array<AutocompletePuzzle>
     */
    public function byBrandId(
        string $brandId,
        null|string $secretPuzzlesOfCompetitionId = null,
        null|string $secretPuzzlesAddedByPlayerId = null,
    ): array {
        return $this->ofBrand($brandId, $secretPuzzlesOfCompetitionId, $secretPuzzlesAddedByPlayerId, null);
    }

    /**
     * One puzzle of its brand's public picker list (byBrandId() without an organiser's secret puzzles), exactly as the
     * list gives it - null when the list would not hold it (a secret puzzle, a puzzle of another brand). The add form
     * shows a refused save's chosen puzzle with it until the brand's list has come.
     */
    public function oneOfBrand(string $brandId, string $puzzleId): null|AutocompletePuzzle
    {
        if (Uuid::isValid($brandId) === false || Uuid::isValid($puzzleId) === false) {
            return null;
        }

        return $this->ofBrand($brandId, null, null, $puzzleId)[0] ?? null;
    }

    /**
     * @return list<AutocompletePuzzle>
     */
    private function ofBrand(
        string $brandId,
        null|string $secretPuzzlesOfCompetitionId,
        null|string $secretPuzzlesAddedByPlayerId,
        null|string $onlyPuzzleId,
    ): array {
        $params = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'manufacturerId' => $brandId,
        ];
        $secretPuzzlesOfCompetition = '';
        $onlyPuzzle = '';

        if ($onlyPuzzleId !== null) {
            $onlyPuzzle = 'AND puzzle.id = :onlyPuzzleId';
            $params['onlyPuzzleId'] = $onlyPuzzleId;
        }

        if ($secretPuzzlesOfCompetitionId !== null) {
            $secretPuzzlesOfCompetition = 'OR puzzle.id IN (
            SELECT crp.puzzle_id
            FROM competition_round_puzzle crp
            INNER JOIN competition_round cr ON cr.id = crp.round_id
            WHERE cr.competition_id = :competitionId
        )';
            $params['competitionId'] = $secretPuzzlesOfCompetitionId;
        }

        // The organiser's own secret puzzles that are in no round any more (removed from theirs) - re-added, not created
        // again as a duplicate
        if ($secretPuzzlesAddedByPlayerId !== null) {
            $secretPuzzlesOfCompetition .= ' OR (puzzle.added_by_user_id = :secretAddedBy AND NOT EXISTS (
            SELECT 1 FROM competition_round_puzzle orphan_crp WHERE orphan_crp.puzzle_id = puzzle.id
        ))';
            $params['secretAddedBy'] = $secretPuzzlesAddedByPlayerId;
        }

        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.pieces_count,
    puzzle.approved AS puzzle_approved,
    manufacturer.name AS manufacturer_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE ean END AS puzzle_ean,
    -- A secret picture's brand code gives the box away just like its EAN
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.identification_number END AS puzzle_identification_number
FROM puzzle
INNER JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
WHERE
    manufacturer_id = :manufacturerId
    AND (
        puzzle.hide_until IS NULL
        OR puzzle.hide_until <= :now::timestamp
        {$secretPuzzlesOfCompetition}
    )
    {$onlyPuzzle}
ORDER BY puzzle.name ASC, manufacturer_name ASC, pieces_count ASC
SQL;

        $data = $this->database
            ->executeQuery($query, $params)
            ->fetchAllAssociative();

        return array_map(static function (array $row): AutocompletePuzzle {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_alternative_names: string,
             *     manufacturer_name: string,
             *     pieces_count: int,
             *     puzzle_approved: bool,
             *     puzzle_ean: null|string,
             *     puzzle_identification_number: null|string
             * } $row
             */

            return AutocompletePuzzle::fromDatabaseRow($row);
        }, $data);
    }
}
