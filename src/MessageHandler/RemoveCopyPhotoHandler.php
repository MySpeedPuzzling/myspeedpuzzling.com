<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\RemoveCopyPhoto;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The row goes now; the two objects after the commit, and only when no other row references them
 * (DeleteCopyPhotoObjects → DeleteUnreferencedStoredFiles: a copy of the item in another collection shares them).
 * Its public copies on listings go with it (ListingPhotosGoing::copyPhotosGoing()).
 */
#[AsMessageHandler]
readonly final class RemoveCopyPhotoHandler
{
    public function __construct(
        private CopyPhotoRepository $copyPhotoRepository,
        private ListingPhotosGoing $listingPhotosGoing,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CopyPhotoNotFound
     */
    public function __invoke(RemoveCopyPhoto $message): void
    {
        $photo = $this->copyPhotoRepository->getOnItemOf($message->copyPhotoId, $message->collectionItemId, $message->playerId);
        $paths = [$photo->path, $photo->thumbnailPath];

        $this->listingPhotosGoing->copyPhotosGoing([$photo]);
        $this->copyPhotoRepository->delete($photo);

        $this->messageBus->dispatch(new DeleteCopyPhotoObjects($paths), [new DispatchAfterCurrentBusStamp()]);
    }
}
