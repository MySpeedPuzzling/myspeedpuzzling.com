<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Who has a puzzle an organization has lent out - for whoever may lend it (organization-collections.md O7, O20), the
 * same name as the "Lent to …" badge on the collection page.
 */
readonly final class ClubLoanHolder
{
    public function __construct(
        /** Null: somebody without an account */
        public null|string $playerId,
        public string $name,
    ) {
    }

    public function is(string $playerId): bool
    {
        return $this->playerId === strtolower($playerId);
    }
}
