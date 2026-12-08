<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\DeleteGallery;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `DeleteGallery`: the album, its items and its chosen people go (foreign keys
 * cascade); the photos are the results' and stay. Its link and card answer the one 404 from then on.
 */
#[AsMessageHandler]
readonly final class DeleteGalleryHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
    ) {
    }

    /**
     * @throws GalleryNotFound
     */
    public function __invoke(DeleteGallery $message): void
    {
        $this->galleryRepository->delete(
            $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId),
        );
    }
}
