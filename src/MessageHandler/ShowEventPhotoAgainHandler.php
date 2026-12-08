<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ShowEventPhotoAgain;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.2 - see ShowEventPhotoAgain. Idempotent.
 */
#[AsMessageHandler]
readonly final class ShowEventPhotoAgainHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private EventPhotosManagement $eventPhotosManagement,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     * @throws EventPhotosNotManageable
     * @throws PlayerNotFound
     */
    public function __invoke(ShowEventPhotoAgain $message): void
    {
        $photo = $this->eventPhotosManagement->communityPhotoOf($message->photoId, $message->competitionId);

        $this->eventPhotosManagement->assertManages($this->playerRepository->get($message->playerId), $photo->competition);

        $photo->showOnEventAgain();
    }
}
