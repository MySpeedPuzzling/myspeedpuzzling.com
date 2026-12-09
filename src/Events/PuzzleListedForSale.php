<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;

/**
 * A listing went onto the marketplace - created published, or published again (SellSwapListItem). Home's feed turns it
 * into a `listing` row (docs/features/home-feed/phase-2-feed.md). Asynchronous (the Events\* rule).
 */
readonly final class PuzzleListedForSale
{
    public function __construct(
        public UuidInterface $listingId,
    ) {
    }
}
