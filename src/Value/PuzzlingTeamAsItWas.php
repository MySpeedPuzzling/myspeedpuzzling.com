<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A pair or team without results at the moment it was deleted: everything Undo puts back (docs/features/undo.md). It waits in the
 * player's session and never goes through the page - a member may be private to the player.
 */
readonly final class PuzzlingTeamAsItWas
{
    /**
     * @param list<PuzzlingTeamMemberAsItWas> $members
     * @param list<PuzzlingTeamArchiveAsItWas> $archives who keeps it out of their shortcuts
     */
    public function __construct(
        public string $teamId,
        public string $compositionKey,
        public int $size,
        public DateTimeImmutable $createdAt,
        public null|string $name,
        public null|string $namedById,
        public null|DateTimeImmutable $namedAt,
        public null|string $preparedById,
        public array $members,
        public array $archives,
    ) {
    }

    public function hasMember(string $playerId): bool
    {
        return array_any($this->members, static fn (PuzzlingTeamMemberAsItWas $member): bool => $member->playerId === strtolower($playerId));
    }
}
