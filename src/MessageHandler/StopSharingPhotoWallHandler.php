<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `StopSharingPhotoWall`: the wall goes to `only_me` and remembers the stop; a wall never
 * shared has nothing to stop
 */
#[AsMessageHandler]
readonly final class StopSharingPhotoWallHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(StopSharingPhotoWall $message): void
    {
        $wall = $this->galleryRepository->photoWallOf($this->playerRepository->get($message->playerId));
        $wall?->changeVisibility(GalleryVisibility::OnlyMe, false, null, $this->clock->now());
    }
}
