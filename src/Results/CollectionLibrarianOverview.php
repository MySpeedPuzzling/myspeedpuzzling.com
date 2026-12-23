<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One librarian of an organization's collection, for the organization's team (organization-collections.md O23). A player
 * private to the team member looking is a masked row: id, name and picture null (PrivateProfileAccess) - the entry's own id
 * is what takes them off the list.
 */
readonly final class CollectionLibrarianOverview
{
    public function __construct(
        public string $collectionLibrarianId,
        public null|string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|string $playerAvatar,
        public bool $isPrivate,
    ) {
    }
}
