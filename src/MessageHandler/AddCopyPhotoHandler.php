<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\AddCopyPhoto;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoStorage;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Adds a photo of the player's own copy to their collection item (docs/features/collections/home-collection/README.md
 * "Photos of your copy"): refuses a photo beyond CopyPhotoLimits::MAX_PER_ITEM before anything is processed, writes the
 * two private objects (CopyPhotoStorage) and then the row - after the item's last photo.
 *
 * The objects are written inside the message's transaction, as the add-result form's handlers write a finish photo:
 * nothing is stored when the picture can not be read; when the commit fails after the write, the objects are
 * unreferenced and the daily prune takes them. Two attaches of one item at the same moment could both see five - the
 * page sends its attaches one after the other; a seventh that slips through is harmless (a merge can give more too).
 */
#[AsMessageHandler]
readonly final class AddCopyPhotoHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private CopyPhotoStorage $copyPhotoStorage,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     * @throws NotPossibleOnThisList the item is on a list of puzzles the player does not (necessarily) have
     * @throws CopyPhotoLimitReached
     * @throws CopyPhotoUnreadable
     */
    public function __invoke(AddCopyPhoto $message): void
    {
        $item = $this->collectionItemRepository->get($message->collectionItemId);

        if (strtolower($item->player->id->toString()) !== strtolower($message->playerId)) {
            throw new CollectionItemNotFound();
        }

        if ($item->countsAsOwned() === false) {
            throw new NotPossibleOnThisList();
        }

        $photos = $this->copyPhotoRepository->ofCollectionItems([$item]);

        if (count($photos) >= ($message->onlyWithoutPhoto ? 1 : CopyPhotoLimits::MAX_PER_ITEM)) {
            throw new CopyPhotoLimitReached();
        }

        // Positions are not unique and may have gaps (a removed photo, two items that became one): after the last one
        $position = 0;

        foreach ($photos as $photo) {
            $position = max($position, $photo->position + 1);
        }

        $stored = $this->copyPhotoStorage->store($item->player->id->toString(), $message->photo, $message->browserMetadata);

        $this->copyPhotoRepository->save(new CopyPhoto(
            id: $message->copyPhotoId,
            belongsTo: $item,
            path: $stored->path,
            thumbnailPath: $stored->thumbnailPath,
            position: $position,
            caption: null,
            uploadMetadata: $stored->uploadMetadata,
            createdAt: $this->clock->now(),
        ));
    }
}
