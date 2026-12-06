<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingPhotos;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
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

        $photos = $this->copyPhotoUrls->ofOwnPuzzle($listing->puzzle->id->toString());
        $shown = [];
        $orphans = [];

        foreach ($this->listingPhotoRepository->ofListing($listing) as $listingPhoto) {
            if ($listingPhoto->copyPhoto !== null) {
                $shown[$listingPhoto->copyPhoto->id->toString()] = true;
            } else {
                $orphans[] = ['id' => $listingPhoto->id->toString(), 'path' => $listingPhoto->path];
            }
        }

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
