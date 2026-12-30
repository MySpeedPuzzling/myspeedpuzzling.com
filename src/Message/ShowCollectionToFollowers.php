<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A member of the organization's team says whether the puzzles of its collection are named on the wishlists of the people
 * who follow the organization (organization-collections.md O29).
 */
readonly final class ShowCollectionToFollowers
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public bool $shown,
    ) {
    }
}
