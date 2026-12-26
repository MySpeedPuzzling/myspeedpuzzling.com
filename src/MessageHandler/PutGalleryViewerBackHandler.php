<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutGalleryViewerBack;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\GalleryViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo on "Who can see <album>" (docs/features/undo.md "People").
 */
#[AsMessageHandler]
readonly final class PutGalleryViewerBackHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GalleryViewerRepository $galleryViewerRepository,
        private PlayerRepository $playerRepository,
        private PeopleWhoComeBack $peopleWhoComeBack,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound the album is gone since, or not the owner's
     * @throws PlayerNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutGalleryViewerBack $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);
        $viewer = $this->playerRepository->get($message->viewerId);

        // Undo tapped twice, or added again somewhere else
        if ($this->galleryViewerRepository->findOne($gallery, $viewer) !== null) {
            return;
        }

        if (
            $gallery->owner->id->equals($viewer->id)
            || $this->peopleWhoComeBack->toGallery($message->ownerId, $message->viewerId) === false
            || $this->galleryViewerRepository->countOf($gallery) >= GalleryViewer::MAX_PER_GALLERY
        ) {
            throw new CanNotBePutBack();
        }

        $this->galleryViewerRepository->save(new GalleryViewer(
            id: Uuid::uuid7(),
            owner: $gallery->owner,
            gallery: $gallery,
            viewer: $viewer,
            addedAt: min($message->addedAt, $this->clock->now()),
        ));
    }
}
