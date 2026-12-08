<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\EditGallery;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Value\GalleryLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `EditGallery`: an album's title and description, the owner's only. A moderator-hidden
 * gallery stays hidden after an edit (§4.3) - only an admin shows it again.
 */
#[AsMessageHandler]
readonly final class EditGalleryHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     */
    public function __invoke(EditGallery $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);
        $title = GalleryLimits::title($message->title);
        $description = GalleryLimits::description($message->description);

        $gallery->rename($title, $description, $this->clock->now());
    }
}
