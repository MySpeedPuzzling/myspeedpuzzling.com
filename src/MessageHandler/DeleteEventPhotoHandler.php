<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Removes an Official event photo (docs/features/galleries.md §4.2): the event's team or an admin. The row goes now, the
 * object once the removal committed (DeleteEventPhotoFiles, async - only event photo keys nothing references). The
 * places of the others are left as they are (gaps are fine: the order reads `sort`, a reorder numbers 1..n again).
 * No purge of cached copies (Q 8). A Community photo is not found here until E3 (the uploader's delete, a report's
 * evidence kept).
 */
#[AsMessageHandler]
readonly final class DeleteEventPhotoHandler
{
    public function __construct(
        private EventPhotoRepository $eventPhotoRepository,
        private PlayerRepository $playerRepository,
        private EventPhotosManagement $eventPhotosManagement,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     * @throws EventPhotosNotManageable
     */
    public function __invoke(DeleteEventPhoto $message): void
    {
        $photo = $this->eventPhotoRepository->get($message->photoId);

        if ($photo->kind !== EventPhotoKind::Official) {
            throw new EventPhotoNotFound();
        }

        $this->eventPhotosManagement->assertManages($this->playerRepository->get($message->playerId), $photo->competition);

        $path = $photo->path;
        $this->eventPhotoRepository->delete($photo);

        $this->messageBus->dispatch(new DeleteEventPhotoFiles([$path]), [new DispatchAfterCurrentBusStamp()]);
    }
}
