<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One librarian of an organization's collection, for the organization's team (organization-collections.md O23). A player
 * private to the team member looking is a masked row: name and picture null (PrivateProfileAccess).
 */
readonly final class CollectionLibrarianOverview
{
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|string $playerAvatar,
        public bool $isPrivate,
    ) {
    }
}
