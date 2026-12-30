<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\ListingPhoto;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\ListingPhotosLimitReached;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\PublishListingPhotos;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\ListingPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\PuzzlesOfListingPhotos;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * D3 (docs/features/collections/home-collection/README.md "On a listing"): the photos a listing shows are exactly the
 * ticked ones afterwards.
 *
 * - A ticked photo must be the seller's own, of one of their collection items of the listing's puzzle (of a whole box: of
 *   one of its puzzles, PuzzlesOfListingPhotos) - anything else
 *   is "not found" and nothing changes. More than ListingPhotoLimits::MAX_PER_LISTING is refused the same way.
 * - Ticked and not shown yet: the private object is COPIED (server side) to a public key under the seller's
 *   `players/<id>/` directory - the private photo is never moved or changed. Two rows of one stored object (an item
 *   copied to another collection) are one photo.
 * - Shown and no longer ticked: the row goes now, the public object after the commit (only when nothing references
 *   it - DeleteCopyPhotoObjects).
 *
 * The copies are written inside the request's transaction (the photo handlers' precedent); a commit that fails after
 * them leaves an unreferenced public object behind.
 */
#[AsMessageHandler]
readonly final class PublishListingPhotosHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private ListingPhotoRepository $listingPhotoRepository,
        private PuzzlesOfListingPhotos $puzzlesOfListingPhotos,
        private Filesystem $filesystem,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws SellSwapListItemNotFound
     * @throws CopyPhotoNotFound
     * @throws ListingPhotosLimitReached
     * @throws FilesystemException
     */
    public function __invoke(PublishListingPhotos $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $listing = $this->sellSwapListItemRepository->get($message->sellSwapListItemId);

        if ($listing->player->id->equals($player->id) === false) {
            throw new SellSwapListItemNotFound();
        }

        // The ticked photos, one per stored object, in the order the form showed them
        /** @var array<string, CopyPhoto> $ticked path => photo */
        $ticked = [];
        $puzzleIds = array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), $this->puzzlesOfListingPhotos->of($listing));

        foreach (array_values(array_unique($message->copyPhotoIds)) as $copyPhotoId) {
            $photo = $this->copyPhotoRepository->getOwnedBy($copyPhotoId, $player);

            if ($photo->collectionItem === null || in_array($photo->collectionItem->puzzle->id->toString(), $puzzleIds, true) === false) {
                throw new CopyPhotoNotFound();
            }

            $ticked[$photo->path] ??= $photo;
        }

        $kept = array_flip($message->keptListingPhotoIds);
        $existing = $this->listingPhotoRepository->ofListing($listing);

        /** @var array<string, ListingPhoto> $shownFrom source path => the published copy */
        $shownFrom = [];
        /** @var list<ListingPhoto> $orphans published photos without a private photo, kept */
        $orphans = [];
        /** @var list<ListingPhoto> $going */
        $going = [];

        foreach ($existing as $listingPhoto) {
            $source = $listingPhoto->copyPhoto;

            if ($source !== null && isset($ticked[$source->path]) && isset($shownFrom[$source->path]) === false) {
                $shownFrom[$source->path] = $listingPhoto;
            } elseif (($source === null && isset($kept[$listingPhoto->id->toString()])) || $this->isOfHiddenPuzzle($listing, $listingPhoto, $puzzleIds)) {
                $orphans[] = $listingPhoto;
            } else {
                $going[] = $listingPhoto;
            }
        }

        if (count($ticked) + count($orphans) > ListingPhotoLimits::MAX_PER_LISTING) {
            throw new ListingPhotosLimitReached();
        }

        $removedPaths = [];

        foreach ($going as $listingPhoto) {
            $removedPaths[] = $listingPhoto->path;
            $this->listingPhotoRepository->delete($listingPhoto);
        }

        $position = 0;
        $now = $this->clock->now();

        foreach ($ticked as $sourcePath => $photo) {
            $shown = $shownFrom[$sourcePath] ?? null;

            if ($shown !== null) {
                $shown->changePosition($position);
            } else {
                $publicPath = ListingPhotoLimits::pathFor($player->id->toString(), $listing->id->toString());
                $this->filesystem->copy($photo->path, $publicPath);
                $this->listingPhotoRepository->save(new ListingPhoto(Uuid::uuid7(), $listing, $photo, $publicPath, $position, $now));
            }

            $position++;
        }

        foreach ($orphans as $listingPhoto) {
            $listingPhoto->changePosition($position);
            $position++;
        }

        if ($removedPaths !== []) {
            $this->messageBus->dispatch(new DeleteCopyPhotoObjects($removedPaths), [new DispatchAfterCurrentBusStamp()]);
        }
    }

    /**
     * A photo of a box's puzzle whose picture was hidden after it was published: the form does not show it, so nobody
     * unticked it. It waits for the reveal like the puzzle.
     *
     * @param array<string> $puzzleIds
     */
    private function isOfHiddenPuzzle(SellSwapListItem $listing, ListingPhoto $photo, array $puzzleIds): bool
    {
        $puzzle = $photo->copyPhoto?->collectionItem?->puzzle;

        return $listing->isOfWholeBox() && $puzzle !== null && in_array($puzzle->id->toString(), $puzzleIds, true) === false;
    }
}
