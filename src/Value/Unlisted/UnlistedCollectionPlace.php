<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * Where a puzzle kept for the player alone is put (docs/features/data-import/unlisted-puzzles.md "In a collection"): one of
 * their own collections, null = the main one, with the comment of the form.
 */
readonly final class UnlistedCollectionPlace
{
    public function __construct(
        public null|string $collectionId,
        public null|string $comment = null,
    ) {
    }
}
