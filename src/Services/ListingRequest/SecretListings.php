<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingRequest;

use SpeedPuzzling\Web\Entity\ListingRequestItem;
use SpeedPuzzling\Web\Entity\ListingRequestOffer;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;

/**
 * Which listings of a request are not to be named to the one who reads about them: a round has hidden the puzzle since it
 * was asked for, or any puzzle of a whole box (the pages: GetListingRequests).
 */
readonly final class SecretListings
{
    public function __construct(
        private SecretPuzzleAccess $secretPuzzleAccess,
        private SellSwapListItemBoxPuzzleRepository $boxPuzzleRepository,
    ) {
    }

    /**
     * @param array<ListingRequestItem|ListingRequestOffer> $listings
     * @return array<string, true> by the id of the row in the request
     */
    public function among(array $listings, string $readerId): array
    {
        $inBoxes = $this->boxPuzzleRepository->ofOffers(array_filter(
            array_map(static fn (ListingRequestItem|ListingRequestOffer $listing): null|SellSwapListItem => $listing->listing, $listings),
            static fn (null|SellSwapListItem $listing): bool => $listing !== null,
        ));
        $puzzlesOf = [];

        foreach ($listings as $listing) {
            $puzzles = [$listing->puzzle->id->toString()];

            foreach ($listing->listing === null ? [] : $inBoxes[$listing->listing->id->toString()] ?? [] as $place) {
                $puzzles[] = $place->puzzle->id->toString();
            }

            $puzzlesOf[$listing->id->toString()] = $puzzles;
        }

        $hidden = $this->secretPuzzleAccess->hiddenFromPlayerAmong(array_merge(...array_values($puzzlesOf)), $readerId);

        return array_fill_keys(
            array_keys(array_filter($puzzlesOf, static fn (array $puzzles): bool => array_any($puzzles, static fn (string $id): bool => isset($hidden[$id])))),
            true,
        );
    }
}
