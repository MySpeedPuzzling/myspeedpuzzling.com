<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The whole box an offer is for: its name as the seller wrote it, and the puzzles in it that may be shown, in the order of
 * the box. Only what the website shows, and nothing says when there are more.
 */
final class SellSwapBoxResponse
{
    public function __construct(
        public string $name,
        /** @var list<SellSwapBoxPuzzleResponse> */
        public array $puzzles,
    ) {
    }
}
