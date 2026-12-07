<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Repository\EventHiddenResultRepository;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Value\GallerySource;

/**
 * Copies of a result are removed and one stays ("Keep this one", docs/features/duplicate-results.md): the albums and
 * event hides that named a copy must not lose it (docs/features/galleries.md §4.7). Called before the copies are
 * deleted - otherwise their rows would go with them (the foreign keys cascade).
 *
 * - A copy's album item moves to the kept result, unless the album has the kept result already (one item per result),
 *   or its owner may not edit the kept result (D3: an album only ever lists the owner's own results) - then it goes.
 * - A gallery whose cover was a copy takes the kept result as its cover when it lists it, else the first item again.
 * - An event's hide of a copy moves to the kept result, unless the kept result is hidden on that event already.
 *
 * Entity moves through repository methods, never a set-based statement: a result sits in a handful of albums at most.
 */
readonly final class GalleryEntriesOfRemovedCopy
{
    public function __construct(
        private GalleryItemRepository $galleryItemRepository,
        private GalleryRepository $galleryRepository,
        private EventHiddenResultRepository $eventHiddenResultRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<PuzzleSolvingTime> $removedCopies
     */
    public function moveTo(array $removedCopies, PuzzleSolvingTime $kept): void
    {
        if ($removedCopies === []) {
            return;
        }

        $now = $this->clock->now();

        /** @var array<string, true> $albumsWithKept */
        $albumsWithKept = [];

        foreach ($this->galleryItemRepository->ofResults([$kept]) as $item) {
            $albumsWithKept[$item->gallery->id->toString()] = true;
        }

        foreach ($this->galleryItemRepository->ofResults($removedCopies) as $item) {
            $galleryId = $item->gallery->id->toString();

            if (isset($albumsWithKept[$galleryId]) || $kept->canBeModifiedBy($item->gallery->owner) === false) {
                $this->galleryItemRepository->delete($item);
                $item->gallery->touch($now);

                continue;
            }

            $item->movedToResult($kept);
            $item->gallery->touch($now);
            $albumsWithKept[$galleryId] = true;
        }

        foreach ($this->galleryRepository->coveredByAnyOf($removedCopies) as $gallery) {
            $listsKept = $gallery->source === GallerySource::PhotoWall
                ? $kept->canBeModifiedBy($gallery->owner)
                : isset($albumsWithKept[$gallery->id->toString()]);

            $gallery->pickCover($listsKept ? $kept : null, $now);
        }

        /** @var array<string, true> $eventsHidingKept */
        $eventsHidingKept = [];

        foreach ($this->eventHiddenResultRepository->ofResults([$kept]) as $hide) {
            $eventsHidingKept[$hide->competition->id->toString()] = true;
        }

        foreach ($this->eventHiddenResultRepository->ofResults($removedCopies) as $hide) {
            $competitionId = $hide->competition->id->toString();

            if (isset($eventsHidingKept[$competitionId])) {
                $this->eventHiddenResultRepository->delete($hide);

                continue;
            }

            $hide->movedToResult($kept);
            $eventsHidingKept[$competitionId] = true;
        }
    }
}
