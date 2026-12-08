<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryPickerResult;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * The owner's finishes with a photo, newest first, for the bulk picker (`photos_select`, `gallery_pick` -
 * docs/features/galleries.md §5.1, §6.4) - one statement with the page and the total. Only for the owner: it lists
 * their private finishes too, marked (`shownToOthers` false = "Only you"). The same results as their photo grid and
 * wall (GetSharedResultPhotos::sqlPlayerResults(): tracked or a member of the pair/team), imported ones excluded.
 */
readonly final class GetGalleryPickerResults
{
    public const int PAGE_SIZE = 60;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{list<GalleryPickerResult>, int} a page and how many finishes there are in all
     */
    public function ofOwner(string $ownerId, null|string $galleryId, int $limit, int $offset): array
    {
        if (Uuid::isValid($ownerId) === false) {
            return [[], 0];
        }

        $results = GetSharedResultPhotos::sqlPlayerResults();
        $shown = ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':playerId');

        $query = <<<SQL
WITH mine AS (
{$results}
)
SELECT
    pst.id AS result_id,
    puzzle.name AS puzzle_name,
    COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
    CASE WHEN pst.finished_at IS NOT NULL THEN pst.finished_at_precision END AS solved_at_precision,
    pst.finished_puzzle_photo AS cover_path,
    1 + (SELECT COUNT(*) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id) AS photos,
    EXISTS (
        SELECT 1 FROM gallery_item gi
        WHERE gi.gallery_id = CAST(:galleryId AS UUID) AND gi.puzzle_solving_time_id = pst.id
    ) AS in_gallery,
    pst.suspicious = false AND {$shown} AS shown_to_others,
    COUNT(*) OVER () AS total
FROM mine
JOIN puzzle_solving_time pst ON pst.id = mine.id
JOIN puzzle ON puzzle.id = pst.puzzle_id
WHERE pst.created_via IS DISTINCT FROM 'event_import'
ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC, pst.id DESC
LIMIT :limit OFFSET :offset
SQL;

        /**
         * @var list<array{
         *     result_id: string,
         *     puzzle_name: string,
         *     solved_at: string,
         *     solved_at_precision: null|string,
         *     cover_path: string,
         *     photos: int|string,
         *     in_gallery: bool,
         *     shown_to_others: bool,
         *     total: int|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            ...GetSharedResultPhotos::playerParameters(strtolower($ownerId)),
            'galleryId' => $galleryId !== null && Uuid::isValid($galleryId) ? strtolower($galleryId) : null,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
            'offset' => max(0, $offset),
        ], [
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        $total = $rows === [] ? 0 : (int) $rows[0]['total'];

        return [array_map(static fn (array $row): GalleryPickerResult => new GalleryPickerResult(
            resultId: $row['result_id'],
            puzzleName: $row['puzzle_name'],
            solvedAt: new DateTimeImmutable($row['solved_at']),
            solvedAtPrecision: DatePrecision::ofStored($row['solved_at_precision']),
            coverPath: $row['cover_path'],
            photos: (int) $row['photos'],
            inGallery: $row['in_gallery'],
            shownToOthers: $row['shown_to_others'],
        ), $rows), $total];
    }
}
