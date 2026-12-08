<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\HideEventPhoto;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.2 - see HideEventPhoto. Community photos of this event only (an Official one is deleted
 * by the team, never hidden); one already hidden changes nothing.
 */
#[AsMessageHandler]
readonly final class HideEventPhotoHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private EventPhotosManagement $eventPhotosManagement,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     * @throws EventPhotosNotManageable
     * @throws PlayerNotFound
     */
    public function __invoke(HideEventPhoto $message): void
    {
        $photo = $this->eventPhotosManagement->communityPhotoOf($message->photoId, $message->competitionId);
        $player = $this->playerRepository->get($message->playerId);

        $this->eventPhotosManagement->assertManages($player, $photo->competition);

        if ($photo->hiddenAt !== null) {
            return;
        }

        $photo->hideFromEvent($player, $this->clock->now());
    }
}
