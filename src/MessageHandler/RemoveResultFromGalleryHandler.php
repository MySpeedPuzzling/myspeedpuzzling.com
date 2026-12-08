<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\RemoveResultFromGallery;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `RemoveResultFromGallery`: the item goes (the result stays); when it was the cover,
 * the first item is the cover again. A result that is not in the gallery changes nothing (a second tap).
 */
#[AsMessageHandler]
readonly final class RemoveResultFromGalleryHandler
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
    public function __invoke(RemoveResultFromGallery $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);

        if (Uuid::isValid($message->resultId) === false) {
            return;
        }

        $resultId = strtolower($message->resultId);

        foreach ($this->galleryItemRepository->ofGallery($gallery) as $item) {
            if ($item->puzzleSolvingTime->id->toString() !== $resultId) {
                continue;
            }

            $now = $this->clock->now();

            if ($gallery->coverSolvingTime?->id->toString() === $resultId) {
                $gallery->pickCover(null, $now);
            }

            $this->galleryItemRepository->delete($item);
            $gallery->touch($now);

            return;
        }
    }
}
