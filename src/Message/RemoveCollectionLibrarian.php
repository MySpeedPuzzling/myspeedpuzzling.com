<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The organization's team takes a librarian off one of its collections (organization-collections.md O23). Named by the
 * entry on the list, never by the player: a librarian private to the team member stays unknown to them.
 */
readonly final class RemoveCollectionLibrarian
{
    public function __construct(
        public string $actingPlayerId,
        public string $collectionId,
        public string $collectionLibrarianId,
    ) {
    }
}
