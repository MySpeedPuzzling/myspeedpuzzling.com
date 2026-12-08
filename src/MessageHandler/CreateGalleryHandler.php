<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Exceptions\GalleryLimitReached;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\GalleryItemsAdded;
use SpeedPuzzling\Web\Services\Gallery\GalleryItemsAppender;
use SpeedPuzzling\Web\Services\Gallery\GalleryMembershipCap;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `CreateGallery`. Everything is checked before anything changes (an EntityManager is
 * not cleared after a rollback):
 * - the cap: free players (and lapsed members) up to GalleryLimits::FREE albums, members unlimited (Q 7) - the photo
 *   wall never counts; a lapsed member keeps every album, only one more is refused;
 * - an album is Only me, Chosen people, Anyone with the link or On my profile (GalleryVisibility::offeredForAlbums());
 * - a private owner shares by link only after the warning (D5);
 * - the first results go through the rules of AddResultsToGallery.
 */
#[AsMessageHandler]
readonly final class CreateGalleryHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private GalleryRepository $galleryRepository,
        private GalleryMembershipCap $galleryMembershipCap,
        private GalleryItemsAppender $galleryItemsAppender,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws GalleryLimitReached
     * @throws PrivateOwnerMustConfirmLink
     * @throws GalleryFull
     */
    public function __invoke(CreateGallery $message): GalleryItemsAdded
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $title = GalleryLimits::title($message->title);
        $description = GalleryLimits::description($message->description);

        if (in_array($message->visibility, GalleryVisibility::offeredForAlbums(), true) === false) {
            throw new \InvalidArgumentException('An album is never shown this way.');
        }

        $cap = $this->galleryMembershipCap->capOf($owner->id->toString());

        if ($cap !== null && $this->galleryRepository->countAlbumsOf($owner) >= $cap) {
            throw new GalleryLimitReached($cap);
        }

        if ($message->visibility === GalleryVisibility::Link && $owner->isPrivate && $message->privateOwnerConfirmed === false) {
            throw new PrivateOwnerMustConfirmLink();
        }

        if (count(array_unique($message->resultIds)) > GalleryLimits::MAX_ITEMS) {
            throw new GalleryFull();
        }

        $now = $this->clock->now();
        $gallery = new Gallery(
            Uuid::fromString($message->galleryId),
            $owner,
            GallerySource::Album,
            $title,
            $description,
            $message->visibility,
            OnlineToken::generate(),
            $owner->isPrivate && $message->privateOwnerConfirmed,
            $now,
        );

        $this->galleryRepository->save($gallery);

        return $this->galleryItemsAppender->append($gallery, [], $message->resultIds, $now);
    }
}
