<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingGalleryWith;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\GalleryViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `StopSharingGalleryWith`: somebody not on the list changes nothing
 */
#[AsMessageHandler]
readonly final class StopSharingGalleryWithHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GalleryViewerRepository $galleryViewerRepository,
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * @throws GalleryNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(StopSharingGalleryWith $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);
        $viewer = $this->playerRepository->get($message->viewerId);
        $chosen = $this->galleryViewerRepository->findOne($gallery, $viewer);

        if ($chosen !== null) {
            $this->galleryViewerRepository->delete($chosen);
        }
    }
}
