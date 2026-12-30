<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\SellSwapListItem;

/**
 * A player's offers of some puzzles, alone and in boxes (docs/features/multi-box/README.md "Who writes offers").
 */
readonly final class OffersOfPuzzles
{
    /** @var list<OfferOfPuzzle> the offers of one puzzle first, then the boxes, the oldest first */
    public array $all;

    /**
     * @param list<OfferOfPuzzle> $all
     */
    public function __construct(array $all)
    {
        usort($all, static fn (OfferOfPuzzle $a, OfferOfPuzzle $b): int => [
            $a->offer->isOfWholeBox(), $a->offer->addedAt, $a->offer->id->toString(),
        ] <=> [
            $b->offer->isOfWholeBox(), $b->offer->addedAt, $b->offer->id->toString(),
        ]);

        $this->all = $all;
    }

    /**
     * "The offer of this puzzle" for each of them, the one the lists show too (GetSellSwapListItems::listingIdOf()): the
     * puzzle alone, else its oldest box. Puzzles of one box lead to one offer, and it is here once.
     *
     * @return list<SellSwapListItem>
     */
    public function chosen(): array
    {
        $offers = [];

        foreach ($this->byPuzzle() as $offer) {
            $offers[$offer->id->toString()] = $offer;
        }

        return array_values($offers);
    }

    /**
     * How many of the puzzles are in an offer. Not the number of offers: a box holds several.
     */
    public function countPuzzles(): int
    {
        return count($this->byPuzzle());
    }

    /**
     * @return array<string, SellSwapListItem> puzzle id => its offer
     */
    private function byPuzzle(): array
    {
        $byPuzzle = [];

        foreach ($this->all as $one) {
            $byPuzzle[$one->puzzle->id->toString()] ??= $one->offer;
        }

        return $byPuzzle;
    }
}
