<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingPhotos;

use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\ListingPhoto;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Repository\ListingPhotoRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The public copies of photos shown on listings that go (docs/features/collections/home-collection/README.md "On a
 * listing", D3): every handler that sells or deletes a listing calls it next to ListingRequestCloser::listingsGoing(),
 * BEFORE the delete (ListingPhotosGoingCoverageTest). The rows go with the listing now (one statement for all of them);
 * the public objects after the commit and only when no row references them any more (DeleteCopyPhotoObjects →
 * DeleteUnreferencedStoredFiles) - a rolled-back sale keeps its photos. The private photos they were made from are
 * never touched - but a private photo the owner deletes takes its public copies off every listing (`copyPhotosGoing()`,
 * Jan 2026-12-06: "deleting a photo must go off everywhere").
 */
readonly final class ListingPhotosGoing
{
    public function __construct(
        private ListingPhotoRepository $listingPhotoRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param array<SellSwapListItem> $listings
     */
    public function listingsGoing(array $listings): void
    {
        $this->delete($this->listingPhotoRepository->ofListings($listings));
    }

    /**
     * Called BEFORE the private photos are deleted (the database would only null the link and keep the public copy)
     *
     * @param array<CopyPhoto> $copyPhotos
     */
    public function copyPhotosGoing(array $copyPhotos): void
    {
        $this->delete($this->listingPhotoRepository->madeFrom($copyPhotos));
    }

    /**
     * @param list<ListingPhoto> $photos
     */
    private function delete(array $photos): void
    {
        $paths = [];

        foreach ($photos as $photo) {
            $paths[] = $photo->path;
            $this->listingPhotoRepository->delete($photo);
        }

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteCopyPhotoObjects(array_values(array_unique($paths))), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
