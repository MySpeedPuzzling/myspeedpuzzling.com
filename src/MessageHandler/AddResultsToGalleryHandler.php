<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\AddResultsToGallery;
use SpeedPuzzling\Web\Repository\GalleryItemRepository;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Results\GalleryItemsAdded;
use SpeedPuzzling\Web\Services\Gallery\GalleryItemsAppender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `AddResultsToGallery` (D3): the owner's own finishes with a photo, not imported,
 * appended in the order given; the rest is skipped and counted (GalleryItemsAppender). A lapsed member's albums can
 * still be filled (§8).
 */
#[AsMessageHandler]
readonly final class AddResultsToGalleryHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GalleryItemRepository $galleryItemRepository,
        private GalleryItemsAppender $galleryItemsAppender,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     * @throws GalleryFull
     */
    public function __invoke(AddResultsToGallery $message): GalleryItemsAdded
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);

        return $this->galleryItemsAppender->append(
            $gallery,
            $this->galleryItemRepository->ofGallery($gallery),
            $message->resultIds,
            $this->clock->now(),
        );
    }
}
