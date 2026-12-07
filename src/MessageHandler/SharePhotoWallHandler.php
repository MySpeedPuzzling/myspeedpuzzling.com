<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `SharePhotoWall`. Everything is checked before anything changes (an EntityManager is
 * not cleared after a rollback):
 * - a private player needs the warning confirmed - unless the link already works for them (confirmed before);
 * - no wall yet: one is created, shared by link with a new token;
 * - shared already (a private owner's Paused link): the token stays, the confirmation is recorded;
 * - stopped: a new token, or the old one when the owner asks to use it again right after a stop (D15).
 */
#[AsMessageHandler]
readonly final class SharePhotoWallHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PrivateOwnerMustConfirmLink
     */
    public function __invoke(SharePhotoWall $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $wall = $this->galleryRepository->photoWallOf($player);
        $now = $this->clock->now();
        $confirmed = $player->isPrivate && $message->privateOwnerConfirmed;

        $alreadyWorks = $wall !== null
            && $wall->visibility === GalleryVisibility::Link
            && ($player->isPrivate === false || $wall->linkSharedWhilePrivate);

        if ($alreadyWorks) {
            return;
        }

        if ($player->isPrivate && $message->privateOwnerConfirmed === false) {
            throw new PrivateOwnerMustConfirmLink();
        }

        if ($wall === null) {
            $this->galleryRepository->save(new Gallery(
                Uuid::uuid7(),
                $player,
                GallerySource::PhotoWall,
                null,
                null,
                GalleryVisibility::Link,
                OnlineToken::generate(),
                $confirmed,
                $now,
            ));

            return;
        }

        $reuse = $message->reuseOldLink && $wall->linkStoppedAt !== null;
        // Already `link` (Paused): changeVisibility() keeps the token whatever it is given
        $wall->changeVisibility(GalleryVisibility::Link, $confirmed, $reuse ? null : OnlineToken::generate(), $now);
    }
}
