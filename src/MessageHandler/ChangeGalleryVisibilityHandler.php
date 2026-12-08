<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\ChangeGalleryVisibility;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ChangeGalleryVisibility` for albums (the photo wall has SharePhotoWall /
 * StopSharingPhotoWall). Everything is checked before anything changes:
 * - an album is Only me, Chosen people, Anyone with the link or On my profile (GalleryVisibility::offeredForAlbums());
 * - a private owner shares by link only after the warning - a link that works already (confirmed before) needs nothing;
 * - entering `link` takes a new token, unless the owner reuses the old one right after a stop (D15); leaving it for
 *   `only_me` remembers the stop (Gallery::changeVisibility()).
 */
#[AsMessageHandler]
readonly final class ChangeGalleryVisibilityHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     * @throws PrivateOwnerMustConfirmLink
     */
    public function __invoke(ChangeGalleryVisibility $message): void
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->ownerId);

        if (in_array($message->visibility, GalleryVisibility::offeredForAlbums(), true) === false) {
            throw new \InvalidArgumentException('An album is never shown this way.');
        }

        $ownerIsPrivate = $gallery->owner->isPrivate;
        $alreadyWorks = $gallery->visibility === GalleryVisibility::Link
            && ($ownerIsPrivate === false || $gallery->linkSharedWhilePrivate);

        if ($message->visibility === GalleryVisibility::Link) {
            if ($alreadyWorks) {
                return;
            }

            if ($ownerIsPrivate && $message->privateOwnerConfirmed === false) {
                throw new PrivateOwnerMustConfirmLink();
            }
        }

        $reuse = $message->reuseOldLink && $gallery->linkStoppedAt !== null;

        $gallery->changeVisibility(
            $message->visibility,
            $ownerIsPrivate && $message->privateOwnerConfirmed,
            // Already `link` (a Paused one being confirmed) keeps its token whatever it is given
            $message->visibility === GalleryVisibility::Link && $reuse === false ? OnlineToken::generate() : null,
            $this->clock->now(),
        );
    }
}
