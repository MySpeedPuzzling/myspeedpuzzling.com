<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\GalleryViewersLimitReached;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ShareGalleryWith;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\GalleryViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ShareGalleryWith` - the ShareCollectionWithHandler rules: yourself and somebody
 * already chosen change nothing, at most GalleryViewer::MAX_PER_GALLERY people.
 */
#[AsMessageHandler]
readonly final class ShareGalleryWithHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GalleryViewerRepository $galleryViewerRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * A block between the two is deliberately not checked: an admin-imposed block must never be given away by an error
     * - the row is stored and GalleryAccess ignores it for as long as any block exists (the allow list's rule).
     *
     * @throws GalleryNotFound
     * @throws PlayerNotFound
     * @throws GalleryViewersLimitReached
     */
    public function __invoke(ShareGalleryWith $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);
        $viewer = $this->playerRepository->get($message->viewerId);

        if ($gallery->owner->id->equals($viewer->id)) {
            return;
        }

        if ($this->galleryViewerRepository->findOne($gallery, $viewer) !== null) {
            return;
        }

        if ($this->galleryViewerRepository->countOf($gallery) >= GalleryViewer::MAX_PER_GALLERY) {
            throw new GalleryViewersLimitReached();
        }

        $this->galleryViewerRepository->save(new GalleryViewer(
            id: Uuid::uuid7(),
            owner: $gallery->owner,
            gallery: $gallery,
            viewer: $viewer,
            addedAt: $this->clock->now(),
        ));
    }
}
