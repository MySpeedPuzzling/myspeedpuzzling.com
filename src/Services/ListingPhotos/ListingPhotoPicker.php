<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingPhotos;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\ListingPhotoRepository;
use SpeedPuzzling\Web\Results\ListingPhotos\ListingPhotoChoices;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * The "Show on the listing" picker of the seller's own add / edit listing form (docs/features/collections/
 * home-collection/README.md "On a listing", D3) and what it submitted. The photos come from CopyPhotoUrls (the signed-in
 * player's own, presigned) - the picker is only ever built for the seller's own form. With the flag `COPY_PHOTOS` off
 * nothing is read and nothing is shown.
 */
readonly final class ListingPhotoPicker
{
    public function __construct(
        private CopyPhotoUrls $copyPhotoUrls,
        private ListingPhotoRepository $listingPhotoRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private PuzzlesOfListingPhotos $puzzlesOfListingPhotos,
        #[Autowire(param: 'copyPhotos')]
        private bool $enabled,
    ) {
    }

    public function forNewListing(string $puzzleId): ListingPhotoChoices
    {
        if ($this->enabled === false) {
            return new ListingPhotoChoices();
        }

        return new ListingPhotoChoices($this->copyPhotoUrls->ofOwnPuzzle($puzzleId));
    }

    /**
     * The listing must be the signed-in player's (the edit controller checks it first)
     */
    public function forListing(SellSwapListItem $listing): ListingPhotoChoices
    {
        if ($this->enabled === false) {
            return new ListingPhotoChoices();
        }

        $photos = array_merge(...array_map(
            fn (Puzzle $puzzle): array => $this->copyPhotoUrls->ofOwnPuzzle($puzzle->id->toString()),
            $this->puzzlesOfListingPhotos->of($listing),
        ));
        $sourcePaths = [];
        $orphans = [];

        foreach ($this->listingPhotoRepository->ofListing($listing) as $listingPhoto) {
            if ($listingPhoto->copyPhoto !== null) {
                $sourcePaths[] = $listingPhoto->copyPhoto->path;
            } else {
                $orphans[] = ['id' => $listingPhoto->id->toString(), 'path' => $listingPhoto->path];
            }
        }

        // Shown = its object is: the picker offers one row per object (the main collection's first), which need not be
        // the row the photo was published from - matched by id it would show unticked and be taken off on the next save
        $shown = array_fill_keys(
            $this->copyPhotoRepository->idsOnObjectsOf($listing->player->id->toString(), array_values(array_unique($sourcePaths))),
            true,
        );

        return new ListingPhotoChoices($photos, $shown, $orphans);
    }

    /**
     * What the picker submitted, a submitted form's request re-rendered keeps it: null when the form showed no picker
     * (then the listing's photos are left as they are).
     *
     * @return null|array{photos: list<string>, kept: list<string>}
     */
    public function submitted(Request $request): null|array
    {
        if ($this->enabled === false || $request->request->getString(ListingPhotoChoices::INPUT_SHOWN) !== '1') {
            return null;
        }

        $ids = static fn (string $name): array => array_values(array_filter(
            $request->request->all($name),
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        ));

        return ['photos' => $ids(ListingPhotoChoices::INPUT), 'kept' => $ids(ListingPhotoChoices::INPUT_KEPT)];
    }

    /**
     * The choices as the submitted form left them (a form re-rendered with its errors keeps the ticks)
     *
     * @param null|array{photos: list<string>, kept: list<string>} $submitted
     */
    public static function withSubmitted(ListingPhotoChoices $choices, null|array $submitted): ListingPhotoChoices
    {
        if ($submitted === null) {
            return $choices;
        }

        return new ListingPhotoChoices(
            $choices->photos,
            array_fill_keys($submitted['photos'], true),
            $choices->orphans,
            array_fill_keys($submitted['kept'], true),
        );
    }
}
