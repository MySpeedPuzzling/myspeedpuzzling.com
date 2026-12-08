<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\ResetGalleryLink;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ResetGalleryLink` - the `RegenerateCompetitionDisplayToken` pattern: a new token,
 * the old link and its card stop working
 */
#[AsMessageHandler]
readonly final class ResetGalleryLinkHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     */
    public function __invoke(ResetGalleryLink $message): void
    {
        $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId)
            ->resetLink(OnlineToken::generate(), $this->clock->now());
    }
}
