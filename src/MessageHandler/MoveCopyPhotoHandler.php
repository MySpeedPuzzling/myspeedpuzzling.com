<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Message\MoveCopyPhoto;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Value\CopyPhotoMove;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One place left or right among the item's photos, in the order the page shows them (position, then id - positions
 * are not unique after two items became one). The item's photos are numbered 0..n-1 again, so the order is plain from
 * then on. At either end nothing changes.
 */
#[AsMessageHandler]
readonly final class MoveCopyPhotoHandler
{
    public function __construct(
        private CopyPhotoRepository $copyPhotoRepository,
    ) {
    }

    /**
     * @throws CopyPhotoNotFound
     */
    public function __invoke(MoveCopyPhoto $message): void
    {
        $photo = $this->copyPhotoRepository->getOnItemOf($message->copyPhotoId, $message->collectionItemId, $message->playerId);
        $item = $photo->collectionItem;

        if ($item === null) {
            throw new CopyPhotoNotFound();
        }

        $photos = $this->copyPhotoRepository->ofCollectionItems([$item]);
        $index = null;

        foreach ($photos as $at => $one) {
            if ($one->id->equals($photo->id)) {
                $index = $at;
            }
        }

        if ($index === null) {
            throw new CopyPhotoNotFound();
        }

        $other = $message->direction === CopyPhotoMove::Left ? $index - 1 : $index + 1;

        if (isset($photos[$other])) {
            [$photos[$index], $photos[$other]] = [$photos[$other], $photos[$index]];
        }

        foreach ($photos as $position => $one) {
            $one->changePosition($position);
        }
    }
}
