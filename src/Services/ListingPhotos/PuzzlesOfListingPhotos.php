<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingPhotos;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;

/**
 * Whose copies an offer can show photos of: its puzzle, or every puzzle of its box. A puzzle of a box that is secret now,
 * or whose picture is, counts as one we do not know (docs/features/multi-box/README.md "Who reads offers").
 */
readonly final class PuzzlesOfListingPhotos
{
    public function __construct(
        private SellSwapListItemBoxPuzzleRepository $listingBoxPuzzleRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Puzzle>
     */
    public function of(SellSwapListItem $listing): array
    {
        if ($listing->isOfWholeBox() === false) {
            return [$listing->puzzle];
        }

        $now = $this->clock->now();

        return array_values(array_filter(
            $this->listingBoxPuzzleRepository->puzzlesOf($listing),
            static fn (Puzzle $puzzle): bool => $puzzle->isImageHiddenAt($now) === false,
        ));
    }
}
