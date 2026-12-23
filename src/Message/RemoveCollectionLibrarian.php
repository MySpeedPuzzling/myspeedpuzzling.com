<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The organization's team takes a librarian off one of its collections, or a librarian stops themselves
 * (organization-collections.md O23).
 */
readonly final class RemoveCollectionLibrarian
{
    public function __construct(
        public string $actingPlayerId,
        public string $collectionId,
        public string $librarianId,
    ) {
    }
}
