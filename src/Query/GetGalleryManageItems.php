<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryManageItem;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Services\ResultPhotos\UnboxedRoundPhotosHold;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\GalleryItemState;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;

/**
 * Every item of an album for its owner's page (`my_gallery`, docs/features/galleries.md §3.2 "Two owner views", §6.2) -
 * one statement, in the owner's order, with why an item is not shown to others (GalleryItemState). Never for anybody
 * but the owner (the controller asks GalleryAccess::canEdit()): it lists the owner's private finishes too.
 *
 * "Shown" is exactly what the guest with the link gets for the same item (GetSharedResultPhotos::ofGallery(), the
 * owner's view: AlbumItemsSource + listedPhotos() under ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone()) -
 * the same fragment, the same conditions (GetGalleryManageItemsTest pins the two together).
 */
readonly final class GetGalleryManageItems
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<GalleryManageItem>
     */
    public function of(string $galleryId, string $ownerId): array
    {
        if (Uuid::isValid($galleryId) === false || Uuid::isValid($ownerId) === false) {
            return [];
        }

        $editable = ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId');
        $shownToEveryone = ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId');
        $heldByItsRound = UnboxedRoundPhotosHold::sqlHeld('pst');
        $extraPhotos = ResultPhotoPaths::sqlColumn('pst');

        $query = <<<SQL
SELECT
    pst.id AS result_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
    CASE WHEN pst.finished_at IS NOT NULL THEN pst.finished_at_precision END AS solved_at_precision,
    pst.finished_puzzle_photo,
    {$extraPhotos},
    {$editable} AS editable,
    pst.player_id IS NOT DISTINCT FROM CAST(:ownerId AS UUID) AS tracked_by_owner,
    pst.player_id IS NOT NULL AS has_tracker,
    pst.suspicious,
    EXISTS (
        SELECT 1 FROM result_media
        WHERE result_media.puzzle_solving_time_id = pst.id AND result_media.photos_public
    ) AS switched_on,
    (puzzle.hide_until IS NOT NULL AND puzzle.hide_until > :now::timestamp)
        OR (puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp)
        OR {$heldByItsRound} AS puzzle_hidden,
    {$shownToEveryone} AS shown_fragment,
    pst.id = g.cover_solving_time_id AS picked_cover
FROM gallery_item gi
JOIN gallery g ON g.id = gi.gallery_id
JOIN puzzle_solving_time pst ON pst.id = gi.puzzle_solving_time_id
JOIN puzzle ON puzzle.id = pst.puzzle_id
WHERE gi.gallery_id = :galleryId
    AND g.owner_id = :ownerId
ORDER BY gi.sort, gi.added_at, gi.id
SQL;

        /**
         * @var list<array{
         *     result_id: string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     solved_at: string,
         *     solved_at_precision: null|string,
         *     finished_puzzle_photo: null|string,
         *     extra_photos: null|string,
         *     editable: bool,
         *     tracked_by_owner: bool,
         *     has_tracker: bool,
         *     suspicious: bool,
         *     switched_on: bool,
         *     puzzle_hidden: bool,
         *     shown_fragment: bool,
         *     picked_cover: null|bool,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'galleryId' => strtolower($galleryId),
            'ownerId' => strtolower($ownerId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $pickedCover = array_any($rows, static fn (array $row): bool => $row['picked_cover'] === true);
        $items = [];

        foreach ($rows as $row) {
            $state = self::state(
                editable: $row['editable'],
                hasPhoto: $row['finished_puzzle_photo'] !== null,
                hasTracker: $row['has_tracker'],
                suspicious: $row['suspicious'],
                shownFragment: $row['shown_fragment'],
                puzzleHidden: $row['puzzle_hidden'],
                switchedOn: $row['switched_on'],
                trackedByOwner: $row['tracked_by_owner'],
            );
            $photos = $state === GalleryItemState::NotYours || $row['finished_puzzle_photo'] === null
                ? []
                : [$row['finished_puzzle_photo'], ...ResultPhotoPaths::fromJson($row['extra_photos'])];
            // No cover picked: the first finish with a photo is the cover (the card's and the list's rule)
            $isCover = $pickedCover
                ? $row['picked_cover'] === true
                : $photos !== [] && array_any($items, static fn (GalleryManageItem $item): bool => $item->photos !== []) === false;

            $items[] = new GalleryManageItem(
                resultId: $row['result_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                solvedAt: new DateTimeImmutable($row['solved_at']),
                solvedAtPrecision: DatePrecision::ofStored($row['solved_at_precision']),
                photos: $photos,
                state: $state,
                isCover: $isCover,
            );
        }

        return $items;
    }

    private static function state(bool $editable, bool $hasPhoto, bool $hasTracker, bool $suspicious, bool $shownFragment, bool $puzzleHidden, bool $switchedOn, bool $trackedByOwner): GalleryItemState
    {
        return match (true) {
            $editable === false => GalleryItemState::NotYours,
            $hasPhoto === false => GalleryItemState::NoPhoto,
            // The conditions of the guest's listing (listedPhotos() + AlbumItemsSource), nothing else
            $hasTracker && $suspicious === false && $shownFragment => GalleryItemState::Shown,
            $suspicious => GalleryItemState::NeedsVerification,
            $puzzleHidden => GalleryItemState::HiddenPuzzle,
            $switchedOn === false && $trackedByOwner => GalleryItemState::OnlyYou,
            $switchedOn === false => GalleryItemState::TeammateDecides,
            default => GalleryItemState::PrivateTeammate,
        };
    }
}
