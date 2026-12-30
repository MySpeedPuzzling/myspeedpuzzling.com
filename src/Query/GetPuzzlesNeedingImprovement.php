<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\BrandNeedingImprovement;
use SpeedPuzzling\Web\Results\PuzzleImprovementHint;
use SpeedPuzzling\Web\Results\PuzzleNeedingImprovement;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\ImprovementFilter;
use SpeedPuzzling\Web\Value\ImprovementNeed;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * Approved, visible puzzles players can help complete (docs/features/puzzles-needing-improvement.md): without an EAN
 * (unless a moderator confirmed the box has no barcode at all),
 * or with a picture the image pipeline's `crop_trust` analysis marks as needing a better one (`resolution` set, unless a
 * moderator found that very picture fine: `puzzle.picture_resolution_confirmed_fingerprint`), and -
 * for admins and community moderators only - a picture that may not show the puzzle at all (`notThePicture`, "Check the
 * picture") unless a moderator confirmed that very picture (`puzzle.picture_confirmed_fingerprint`). An analysis counts
 * only while it describes the puzzle's current picture (its fingerprint). Order: the puzzles with a need nobody has
 * suggested anything for yet first, then those whose every need waits for review - each by the most solved (people
 * scan and search those most).
 *
 * Performance (production-sized copy, 2026-11-23, numbers in the doc): the filter joins only the analyses that mark
 * something (~5 500 of ~41 000) and by the puzzle id alone, the fingerprint is compared for those rows only - joining
 * every analysis on the fingerprint hashed md5() of every picture and read every payload (~70 ms a statement). The
 * badges are computed for the page's rows only, after the cut. The EAN filter joins no analysis at all.
 */
readonly final class GetPuzzlesNeedingImprovement
{
    public const int BRAND_FILTER_MIN_PUZZLES = 3;

    // The image pipeline's `low_resolution_artwork` line (tools/puzzle-vision artwork_refine.py LOW_RES_ARTWORK): the
    // puzzle's picture is shorter than this on its longer side - the page tells players what is wanted
    public const int WANTED_IMAGE_PIXELS = 700;

    // Takes a puzzle whose every listed need waits for review below every other one in the sort - more than any puzzle
    // was ever solved
    private const int SETTLED_PENALTY = 1_000_000_000;

    // The artwork fills less of the photo's longer side than this: it is a part of a bigger photo (a box, a table)
    private const float ARTWORK_PART_OF_PHOTO = 0.8;

    private const string NOT_SECRET = <<<SQL
(puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now)
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now)
SQL;

    private const string VISIBLE = "puzzle.approved = true\n    AND " . self::NOT_SECRET;

    // Nobody suggested a barcode, or that the box has none
    private const string NO_BARCODE_SUGGESTED = <<<SQL
NOT EXISTS (
        SELECT 1 FROM puzzle_change_request
        WHERE puzzle_change_request.puzzle_id = puzzle.id
            AND puzzle_change_request.status = 'pending'
            AND ((puzzle_change_request.proposed_ean IS NOT NULL AND puzzle_change_request.proposed_ean <> '') OR puzzle_change_request.proposed_ean_absent = true)
    )
SQL;

    // A box confirmed to carry no barcode at all (Puzzle::$eanAbsentConfirmedAt) misses nothing
    private const string EAN_MISSING = "((puzzle.ean IS NULL OR puzzle.ean = '') AND puzzle.ean_absent_confirmed_at IS NULL)";

    // The marks of a crop_trust payload (%s = the analysis' alias). `resolution` is null or a list of reasons
    // (low_resolution_artwork, small_original); `->` gives the JSON null as a jsonb value, so the type is what tells
    private const string MARK_RESOLUTION = "(jsonb_typeof(%s.result -> 'resolution') = 'array' AND %s.result -> 'resolution' <> '[]'::jsonb)";

    private const string MARK_NOT_THE_PICTURE = "(%s.result -> 'notThePicture' = 'true'::jsonb)";

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function count(ImprovementFilter $filter): int
    {
        [$from, $where, $parameters] = $this->filtered($filter, withBrand: true);

        $count = $this->database->fetchOne("SELECT COUNT(*) {$from} WHERE {$where}", $parameters);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The puzzles in any of the player's collections whose barcode is missing and nobody has suggested one yet - the
     * number the "Scan the barcodes of your puzzles" banner names (Collections:BarcodesHint). A puzzle with an EAN (or
     * "no barcode") waiting for review is not counted: the player may have suggested it already.
     */
    /**
     * @param null|HintType $unlessDismissed 0 at once when the player dismissed this hint - the banner's one statement
     */
    public function countBarcodesToScanInCollections(string $playerId, null|HintType $unlessDismissed = null): int
    {
        [$from, $where, $parameters] = $this->filtered(
            new ImprovementFilter(need: ImprovementNeed::Ean, collectionPlayerId: $playerId),
            withBrand: false,
        );

        if ($unlessDismissed !== null) {
            $where .= "\n    AND NOT EXISTS (SELECT 1 FROM dismissed_hint WHERE dismissed_hint.player_id = :collectionPlayerId AND dismissed_hint.type = :dismissedHint)";
            $parameters['dismissedHint'] = $unlessDismissed->value;
        }

        $noBarcodeSuggested = self::NO_BARCODE_SUGGESTED;
        $query = <<<SQL
SELECT COUNT(*)
{$from}
WHERE {$where}
    AND {$noBarcodeSuggested}
SQL;

        $count = $this->database->fetchOne($query, $parameters);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return list<PuzzleNeedingImprovement>
     */
    public function page(ImprovementFilter $filter, int $limit, int $offset): array
    {
        [$from, $where, $parameters, $imageNeed] = $this->filtered($filter, withBrand: true);
        $eanMissing = self::EAN_MISSING;
        $analysis = $this->analysisOf('page.puzzle_id', 'page.puzzle_image', 'page_analysis', ImageAnalyzer::CropTrust);
        $artwork = $this->analysisOf('page.puzzle_id', 'page.puzzle_image', 'page_artwork', ImageAnalyzer::Artwork);
        $imageNeedsImprovement = sprintf('COALESCE(' . self::MARK_RESOLUTION . ' AND %s, false)', 'page_analysis', 'page_analysis', self::notConfirmed('page.picture_resolution_confirmed_fingerprint', 'page_analysis.image_fingerprint'));
        $wrongPicture = $filter->viewerModerates
            ? sprintf('COALESCE(' . self::MARK_NOT_THE_PICTURE . ' AND %s, false)', 'page_analysis', self::notConfirmed('page.picture_confirmed_fingerprint', 'page_analysis.image_fingerprint'))
            : 'false';
        $eanProposed = 'COALESCE(pending.ean_proposed, false)';
        $imageProposed = 'COALESCE(pending.image_proposed, false)';

        // Every need the filter lists already has a suggestion waiting for review - such puzzles go last, so the first
        // pages are work nobody has done yet (1 728 puzzles had a pending request on 2026-12-06). One integer sort key
        // (the solved count, a billion lower when settled): the boolean as a sort key of its own made the sort of every
        // listed puzzle 1.7x slower on production (image filter 85 vs 52 ms, 2026-12-06)
        $settled = match ($filter->need) {
            ImprovementNeed::All => "((NOT {$eanMissing} OR {$eanProposed}) AND (NOT {$imageNeed} OR {$imageProposed}))",
            ImprovementNeed::Ean => $eanProposed,
            ImprovementNeed::Image, ImprovementNeed::WrongPicture => $imageProposed,
        };

        // The page is cut first and only its rows get the brand, the badges and the picture's size. Sorted by what is
        // settled, the solved count and the id only (paged sorts end on the id) - adding the name made the sort of
        // ~17 000 rows three times slower (45 ms vs 13 ms warm on a production-sized copy, 2026-10-21). The pending
        // requests are few (~1 800) - aggregated once and hash-joined, not looked up for every listed puzzle
        $query = <<<SQL
SELECT
    page.puzzle_id,
    page.puzzle_name,
    page.puzzle_image,
    page.image_ratio,
    page.pieces_count,
    manufacturer.name AS manufacturer_name,
    page.solved_times_count,
    page.ean_missing,
    {$imageNeedsImprovement} AS image_needs_improvement,
    {$wrongPicture} AS wrong_picture,
    page.ean_proposed,
    page.image_proposed,
    page_artwork.result -> 'quality' -> 'artworkPixels' AS artwork_pixels,
    page_artwork.result -> 'quality' -> 'originalSize' AS original_size
FROM (
    SELECT
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        puzzle.image AS puzzle_image,
        puzzle.image_ratio,
        puzzle.pieces_count,
        puzzle.manufacturer_id,
        puzzle.picture_confirmed_fingerprint,
        puzzle.picture_resolution_confirmed_fingerprint,
        COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times_count,
        {$eanMissing} AS ean_missing,
        {$eanProposed} AS ean_proposed,
        {$imageProposed} AS image_proposed,
        CASE WHEN {$settled} THEN COALESCE(puzzle_statistics.solved_times_count, 0) - :settledPenalty ELSE COALESCE(puzzle_statistics.solved_times_count, 0) END AS priority
    {$from}
    LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
    LEFT JOIN (
        SELECT
            puzzle_id,
            -- "The box has no barcode" waits for its review just the same
            bool_or((proposed_ean IS NOT NULL AND proposed_ean <> '') OR proposed_ean_absent = true) AS ean_proposed,
            -- A picture of the box repairs no main picture
            bool_or(proposed_image IS NOT NULL AND proposed_image_place IS DISTINCT FROM 'box') AS image_proposed
        FROM puzzle_change_request
        WHERE status = 'pending'
        GROUP BY puzzle_id
    ) pending ON pending.puzzle_id = puzzle.id
    WHERE {$where}
    ORDER BY priority DESC, puzzle.id
    LIMIT :limit OFFSET :offset
) page
LEFT JOIN manufacturer ON manufacturer.id = page.manufacturer_id
{$analysis}
{$artwork}
ORDER BY page.priority DESC, page.puzzle_id
SQL;

        /** @var list<array{puzzle_id: string, puzzle_name: string, puzzle_image: null|string, image_ratio: null|float|string, pieces_count: int|string, manufacturer_name: null|string, solved_times_count: int|string, ean_missing: bool, image_needs_improvement: bool, wrong_picture: bool, ean_proposed: bool, image_proposed: bool, artwork_pixels: null|string, original_size: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, $parameters + [
            'limit' => $limit,
            'offset' => $offset,
            'settledPenalty' => self::SETTLED_PENALTY,
        ]);

        return array_map(static function (array $row) use ($filter): PuzzleNeedingImprovement {
            $artwork = self::pixels($row['artwork_pixels']);
            $original = self::pixels($row['original_size']);

            return new PuzzleNeedingImprovement(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleImage: $row['puzzle_image'],
                puzzleImageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                piecesCount: (int) $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                solvedTimesCount: (int) $row['solved_times_count'],
                eanMissing: $row['ean_missing'],
                eanProposed: $row['ean_proposed'],
                imageNeedsImprovement: $row['image_needs_improvement'],
                wrongPicture: $row['wrong_picture'],
                imageProposed: $row['image_proposed'],
                imageWidth: $artwork[0] ?? null,
                imageHeight: $artwork[1] ?? null,
                imagePartOfPhoto: $artwork !== null && $original !== null
                    && max($artwork) < self::ARTWORK_PART_OF_PHOTO * max($original),
                resolutionToCheck: $filter->viewerModerates && $row['image_needs_improvement']
                    && $original !== null && max($original) >= self::WANTED_IMAGE_PIXELS,
            );
        }, $rows);
    }

    /**
     * The brands with at least BRAND_FILTER_MIN_PUZZLES puzzles the filter lists (and the selected one), the most such
     * puzzles first - the filter's choices. Every brand would be 1 600+ options, mostly with one puzzle. Within the
     * player's own collections every brand counts - a collection holds few puzzles of each
     *
     * @return list<BrandNeedingImprovement>
     */
    public function brands(ImprovementFilter $filter): array
    {
        [$from, $where, $parameters] = $this->filtered($filter, withBrand: false);

        $query = <<<SQL
SELECT manufacturer.id AS manufacturer_id, manufacturer.name AS manufacturer_name, manufacturer.logo AS manufacturer_logo, COUNT(*) AS puzzles_count
{$from}
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE {$where}
GROUP BY manufacturer.id, manufacturer.name, manufacturer.logo
HAVING COUNT(*) >= :minPuzzles OR manufacturer.id = CAST(:selectedManufacturerId AS uuid)
ORDER BY puzzles_count DESC, manufacturer.name
SQL;

        /** @var list<array{manufacturer_id: string, manufacturer_name: string, manufacturer_logo: null|string, puzzles_count: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, $parameters + [
            'minPuzzles' => $filter->collectionPlayerId === null ? self::BRAND_FILTER_MIN_PUZZLES : 1,
            'selectedManufacturerId' => $filter->manufacturerId,
        ]);

        return array_map(static fn (array $row): BrandNeedingImprovement => new BrandNeedingImprovement(
            manufacturerId: $row['manufacturer_id'],
            manufacturerName: $row['manufacturer_name'],
            puzzlesCount: (int) $row['puzzles_count'],
            manufacturerLogo: $row['manufacturer_logo'],
        ), $rows);
    }

    /**
     * What one puzzle's page tells a signed-in player could be improved - two primary-key lookups in one statement.
     * Null when the puzzle is not on the list at all (unapproved, hidden).
     */
    public function hintForPuzzle(string $puzzleId, bool $viewerModerates): null|PuzzleImprovementHint
    {
        $visible = self::VISIBLE;
        $eanMissing = self::EAN_MISSING;
        $analysis = $this->analysisOf('puzzle.id', 'puzzle.image', 'crop_trust', ImageAnalyzer::CropTrust);
        $imageNeedsImprovement = sprintf('COALESCE(' . self::MARK_RESOLUTION . ' AND %s, false)', 'crop_trust', 'crop_trust', self::notConfirmed('puzzle.picture_resolution_confirmed_fingerprint', 'crop_trust.image_fingerprint'));
        $wrongPicture = $viewerModerates
            ? sprintf('COALESCE(' . self::MARK_NOT_THE_PICTURE . ' AND %s, false)', 'crop_trust', self::notConfirmed('puzzle.picture_confirmed_fingerprint', 'crop_trust.image_fingerprint'))
            : 'false';

        $query = <<<SQL
SELECT
    {$eanMissing} AS ean_missing,
    {$imageNeedsImprovement} AS image_needs_improvement,
    {$wrongPicture} AS wrong_picture
FROM puzzle
{$analysis}
WHERE puzzle.id = :puzzleId AND {$visible}
SQL;

        /** @var false|array{ean_missing: bool, image_needs_improvement: bool, wrong_picture: bool} $row */
        $row = $this->database->fetchAssociative($query, [
            'puzzleId' => $puzzleId,
            'now' => $this->now(),
        ]);

        if ($row === false) {
            return null;
        }

        return new PuzzleImprovementHint(
            eanMissing: $row['ean_missing'],
            imageNeedsImprovement: $row['image_needs_improvement'],
            wrongPicture: $row['wrong_picture'],
        );
    }

    /**
     * Whether the page after a saved result may ask for the puzzle's barcode (RecapBarcodeHint) - one primary-key lookup.
     * Unlike hintForPuzzle() also for a puzzle nobody approved yet: it was just added, the box lies on the table. Quiet while the
     * puzzle is reported as a duplicate, as after "Is it the same puzzle?" - except where the puzzle page is silent about it too.
     */
    public function missesBarcode(string $puzzleId): bool
    {
        $notSecret = self::NOT_SECRET;
        $eanMissing = self::EAN_MISSING;
        $noBarcodeSuggested = self::NO_BARCODE_SUGGESTED;
        $noSecretPuzzle = GetPuzzleMergeRequests::sqlNoSecretPuzzle();

        $query = <<<SQL
SELECT EXISTS (
    SELECT 1 FROM puzzle
    WHERE puzzle.id = :puzzleId
        AND {$notSecret}
        AND {$eanMissing}
        AND {$noBarcodeSuggested}
        AND NOT EXISTS (
            SELECT 1 FROM puzzle_merge_request pmr
            WHERE pmr.status = 'pending'
                AND (pmr.source_puzzle_id = puzzle.id OR pmr.reported_duplicate_puzzle_ids::jsonb @> to_jsonb(ARRAY[puzzle.id::text]))
                AND {$noSecretPuzzle}
        )
)
SQL;

        return $this->database->fetchOne($query, ['puzzleId' => $puzzleId, 'now' => $this->now()]) === true;
    }

    /**
     * The FROM clause (puzzle, plus the marking analyses when the need asks about the image), the WHERE condition,
     * their parameters and the condition "the puzzle needs an image the filter lists" ('false' for the EAN filter,
     * which joins no analysis).
     *
     * @return array{string, string, array<string, null|string>, string}
     */
    private function filtered(ImprovementFilter $filter, bool $withBrand): array
    {
        $parameters = [
            'now' => $this->now(),
        ];
        $conditions = [self::VISIBLE];

        $imageNeedsImprovement = $this->currentMark('resolution_marked', 'picture_resolution_confirmed_fingerprint');
        $wrongPicture = $this->currentMark('not_the_picture', 'picture_confirmed_fingerprint');
        $imageNeed = $filter->viewerModerates
            ? "({$imageNeedsImprovement} OR {$wrongPicture})"
            : $imageNeedsImprovement;

        $conditions[] = match ($filter->need) {
            ImprovementNeed::All => '(' . self::EAN_MISSING . " OR {$imageNeed})",
            ImprovementNeed::Ean => self::EAN_MISSING,
            ImprovementNeed::Image => $imageNeed,
            // Never for other viewers - ImprovementNeed::fromQuery() does not give it to them, this makes sure
            ImprovementNeed::WrongPicture => $filter->viewerModerates ? $wrongPicture : 'false',
        };

        if ($withBrand && $filter->manufacturerId !== null) {
            $conditions[] = 'puzzle.manufacturer_id = :manufacturerId';
            $parameters['manufacturerId'] = $filter->manufacturerId;
        }

        if ($filter->collectionPlayerId !== null) {
            // The puzzles the player has at hand: the system collection and their own ones that count as owned
            $conditions[] = 'EXISTS (SELECT 1 FROM collection_item WHERE collection_item.player_id = :collectionPlayerId AND collection_item.puzzle_id = puzzle.id AND ' . OwnedCollectionItem::condition('collection_item') . ')';
            $parameters['collectionPlayerId'] = $filter->collectionPlayerId;
        }

        return [
            $filter->need === ImprovementNeed::Ean ? 'FROM puzzle' : 'FROM puzzle ' . $this->markingAnalyses(),
            implode("\n    AND ", $conditions),
            $parameters,
            $filter->need === ImprovementNeed::Ean ? 'false' : $imageNeed,
        ];
    }

    /**
     * The crop_trust analyses that mark something, joined by the puzzle only (one row per puzzle and analyzer). The
     * subquery's WHERE is word for word the predicate a partial index would need - keep the analyzer a literal, a bound
     * parameter cannot prove it.
     */
    private function markingAnalyses(): string
    {
        $analyzer = ImageAnalyzer::CropTrust->value;
        $resolution = sprintf(self::MARK_RESOLUTION, 'puzzle_image_analysis', 'puzzle_image_analysis');
        $notThePicture = sprintf(self::MARK_NOT_THE_PICTURE, 'puzzle_image_analysis');

        return <<<SQL
LEFT JOIN (
    SELECT puzzle_id, image_fingerprint, {$resolution} AS resolution_marked, {$notThePicture} AS not_the_picture
    FROM puzzle_image_analysis
    WHERE analyzer = '{$analyzer}' AND ({$resolution} OR {$notThePicture})
) marking ON marking.puzzle_id = puzzle.id
SQL;
    }

    /**
     * A marking analysis that describes the picture the puzzle has now. The CASE evaluates the fingerprint for the
     * marked puzzles only - as a join condition the planner made it a hash key and computed it for every puzzle. Not when
     * a moderator confirmed that picture for this mark (the puzzle's column)
     */
    private function currentMark(string $mark, string $confirmedColumn): string
    {
        $fingerprint = PuzzleImageFingerprint::sql('puzzle.image');
        $notConfirmed = self::notConfirmed("puzzle.{$confirmedColumn}", 'marking.image_fingerprint');

        return "(CASE WHEN marking.puzzle_id IS NULL THEN false ELSE marking.{$mark} AND marking.image_fingerprint = {$fingerprint} AND {$notConfirmed} END)";
    }

    /**
     * A moderator has not confirmed this picture ("Picture is fine", Puzzle::confirmPictureShowsPuzzle() and confirmPictureResolution()) - the
     * analysis' fingerprint is the picture's, compared once the analysis is known to be current
     */
    private static function notConfirmed(string $confirmedColumn, string $fingerprintColumn): string
    {
        return "{$confirmedColumn} IS DISTINCT FROM {$fingerprintColumn}";
    }

    /**
     * The `{"width": …, "height": …}` of an `artwork` payload (JSON text), null when it is not there
     *
     * @return null|array{int, int}
     */
    private static function pixels(null|string $json): null|array
    {
        if ($json === null) {
            return null;
        }

        $size = json_decode($json, true);

        if (!is_array($size) || !is_int($size['width'] ?? null) || !is_int($size['height'] ?? null)) {
            return null;
        }

        return [$size['width'], $size['height']];
    }

    /**
     * One puzzle's analysis of its current picture - for a few rows (index on analyzer + puzzle)
     */
    private function analysisOf(string $puzzleIdColumn, string $imageColumn, string $alias, ImageAnalyzer $analyzer): string
    {
        $fingerprint = PuzzleImageFingerprint::sql($imageColumn);

        return "LEFT JOIN puzzle_image_analysis {$alias} ON {$alias}.analyzer = '{$analyzer->value}' AND {$alias}.puzzle_id = {$puzzleIdColumn} AND {$alias}.image_fingerprint = {$fingerprint}";
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
