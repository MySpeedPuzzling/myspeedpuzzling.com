<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\ReorderGallery;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ReorderGallery`: the owner page posts the full order of result ids. Ids not in the
 * gallery are ignored; items missing from the list keep their relative order at the end; every `sort` is renumbered
 * 1..n (at most GalleryLimits::MAX_ITEMS rows, loaded one statement).
 */
#[AsMessageHandler]
readonly final class ReorderGalleryHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GalleryItemRepository $galleryItemRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     */
    public function __invoke(ReorderGallery $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);
        $items = [];

        foreach ($this->galleryItemRepository->ofGallery($gallery) as $item) {
            $items[$item->puzzleSolvingTime->id->toString()] = $item;
        }

        $ordered = [];

        foreach ($message->order as $resultId) {
            $resultId = strtolower($resultId);

            if (isset($items[$resultId])) {
                $ordered[] = $items[$resultId];
                unset($items[$resultId]);
            }
        }

        // Missing from the list: after the listed ones, in the order they had
        $sort = 0;

        foreach ([...$ordered, ...array_values($items)] as $item) {
            $item->moveTo(++$sort);
        }

        $gallery->touch($this->clock->now());
    }
}
