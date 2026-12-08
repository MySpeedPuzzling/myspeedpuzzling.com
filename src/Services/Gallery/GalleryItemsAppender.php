<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\GalleryItem;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Query\GetGalleryEligibleResults;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\GalleryItemsAdded;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryResultIds;

/**
 * Appends results to an album (docs/features/galleries.md §4.1 `AddResultsToGallery`, also CreateGallery's first
 * results) - under the caller's lock. Only the owner's own finishes with a photo, not imported (D3,
 * GetGalleryEligibleResults); duplicates are skipped; at `max(sort) + 1…` in the order given. Everything is checked
 * before anything is persisted: a full gallery (GalleryLimits::MAX_ITEMS) refuses the whole batch.
 */
readonly final class GalleryItemsAppender
{
    public function __construct(
        private GetGalleryEligibleResults $getGalleryEligibleResults,
        private GalleryItemRepository $galleryItemRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
    ) {
    }

    /**
     * @param list<string> $resultIds
     * @param list<GalleryItem> $items the gallery's items now (none for a gallery being created)
     * @throws GalleryFull
     */
    public function append(Gallery $gallery, array $items, array $resultIds, DateTimeImmutable $now): GalleryItemsAdded
    {
        $requested = count(GalleryResultIds::from($resultIds));
        $present = [];
        $sort = 0;

        foreach ($items as $item) {
            $present[$item->puzzleSolvingTime->id->toString()] = true;
            $sort = max($sort, $item->sort);
        }

        $new = array_values(array_filter(
            $this->getGalleryEligibleResults->among($gallery->owner->id->toString(), $resultIds),
            static fn (string $id): bool => isset($present[$id]) === false,
        ));

        if ($new === []) {
            return new GalleryItemsAdded(0, $requested);
        }

        if (count($items) + count($new) > GalleryLimits::MAX_ITEMS) {
            throw new GalleryFull();
        }

        foreach ($new as $resultId) {
            $this->galleryItemRepository->save(new GalleryItem(
                Uuid::uuid7(),
                $gallery,
                $this->puzzleSolvingTimeRepository->get($resultId),
                ++$sort,
                $now,
            ));
        }

        $gallery->touch($now);

        return new GalleryItemsAdded(count($new), $requested - count($new));
    }
}
