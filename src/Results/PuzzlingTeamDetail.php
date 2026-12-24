<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PuzzlingTeamDetail
{
    public function __construct(
        public string $teamId,
        public null|string $name,
        public int $size,
        /** @var list<PuzzlingTeamMemberView> */
        public array $members,
    ) {
    }

    public function isPair(): bool
    {
        return $this->size === 2;
    }

    /** The people of an imported event team nobody has claimed yet */
    public function unclaimedCount(): int
    {
        return count(array_filter($this->members, static fn (PuzzlingTeamMemberView $member): bool => $member->isAnonymous()));
    }

    /** Only a whole team can be chosen for a new time - another one would be saved smaller (TeamSuggestion::isWhole()) */
    public function isWhole(): bool
    {
        return $this->unclaimedCount() === 0;
    }

    public function hasMember(null|string $playerId): bool
    {
        if ($playerId === null) {
            return false;
        }

        foreach ($this->members as $member) {
            if ($member->playerId === $playerId) {
                return true;
            }
        }

        return false;
    }
}
