<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The organization's team gives one of its collections a librarian (organization-collections.md O23).
 */
readonly final class AddCollectionLibrarian
{
    public function __construct(
        public string $actingPlayerId,
        public string $collectionId,
        public string $librarianId,
    ) {
    }
}
