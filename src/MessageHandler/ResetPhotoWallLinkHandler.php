<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ResetPhotoWallLink;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ResetPhotoWallLink` - the `RegenerateCompetitionDisplayToken` pattern: a new token,
 * the old link, its card and anything that carried it stop working
 */
#[AsMessageHandler]
readonly final class ResetPhotoWallLinkHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws GalleryNotFound the player never shared their wall
     */
    public function __invoke(ResetPhotoWallLink $message): void
    {
        $wall = $this->galleryRepository->photoWallOf($this->playerRepository->get($message->playerId))
            ?? throw new GalleryNotFound();

        $wall->resetLink(OnlineToken::generate(), $this->clock->now());
    }
}
