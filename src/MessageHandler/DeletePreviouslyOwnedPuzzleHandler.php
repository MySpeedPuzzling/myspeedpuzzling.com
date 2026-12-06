<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PreviouslyOwnedPuzzleNotFound;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\DeletePreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PreviouslyOwnedPuzzleRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The entry and its photo rows go now (the sale on the sold/swapped history stays); the photos' objects after the
 * commit, only when no other row references them (DeleteCopyPhotoObjects). Somebody else's entry is "not found".
 */
#[AsMessageHandler]
readonly final class DeletePreviouslyOwnedPuzzleHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PreviouslyOwnedPuzzleRepository $previouslyOwnedPuzzleRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private ListingPhotosGoing $listingPhotosGoing,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PreviouslyOwnedPuzzleNotFound
     */
    public function __invoke(DeletePreviouslyOwnedPuzzle $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $entry = $this->previouslyOwnedPuzzleRepository->getOwnedBy($message->previouslyOwnedPuzzleId, $player);
        $paths = [];
        $photos = $this->copyPhotoRepository->ofPreviouslyOwnedPuzzle($entry);

        // An entry comes from a sale, so its listing is gone - but a public copy left anywhere goes with the photo
        $this->listingPhotosGoing->copyPhotosGoing($photos);

        foreach ($photos as $photo) {
            $paths[] = $photo->path;
            $paths[] = $photo->thumbnailPath;
            $this->copyPhotoRepository->delete($photo);
        }

        $this->previouslyOwnedPuzzleRepository->delete($entry);

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteCopyPhotoObjects(array_values(array_unique($paths))), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
