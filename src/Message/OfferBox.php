<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;

/**
 * A whole box with several puzzles goes on the player's sell/swap list as one offer (docs/features/multi-box/README.md
 * "Who writes offers"). Nothing sends it yet. Whoever does asks for the membership first, like
 * AddPuzzleToSellSwapListController.
 */
readonly final class OfferBox
{
    /**
     * @param UuidInterface $listingId of the new offer - the same message sent twice makes one
     * @param null|list<string> $eventIds as in AddPuzzleToSellSwapList
     */
    public function __construct(
        public UuidInterface $listingId,
        public string $playerId,
        public string $puzzleBoxId,
        public ListingType $listingType,
        public null|float $price,
        public PuzzleCondition $condition,
        public null|string $comment,
        public bool $publishedOnMarketplace = true,
        public null|array $eventIds = null,
    ) {
    }
}
