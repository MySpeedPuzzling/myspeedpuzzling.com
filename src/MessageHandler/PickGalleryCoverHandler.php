<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\PickGalleryCover;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `PickGalleryCover`: one of the album's finishes (its current cover photo), or null =
 * the first item. A result that is not an item of the gallery changes nothing.
 */
#[AsMessageHandler]
readonly final class PickGalleryCoverHandler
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
    public function __invoke(PickGalleryCover $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);

        if ($message->resultId === null) {
            $gallery->pickCover(null, $this->clock->now());

            return;
        }

        if (Uuid::isValid($message->resultId) === false) {
            return;
        }

        foreach ($this->galleryItemRepository->ofGallery($gallery) as $item) {
            if ($item->puzzleSolvingTime->id->toString() === strtolower($message->resultId)) {
                $gallery->pickCover($item->puzzleSolvingTime, $this->clock->now());

                return;
            }
        }
    }
}
