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
        /** What "Who borrows it?" takes for them: `#CODE`, or the name of somebody without an account */
        public string $value,
        /**
         * This loan with this borrower: another one after every lend, pass and return. It names nobody, a form carries it to say
         * what it was drawn with (ClubLoanSeen)
         */
        public string $state,
    ) {
    }

    public function is(string $playerId): bool
    {
        return $this->playerId === strtolower($playerId);
    }

    /**
     * A suggestion of the lend window that is them: whoever has the puzzle is not who gets it next.
     */
    public function isValue(string $value): bool
    {
        return mb_strtolower($this->value) === mb_strtolower($value);
    }
}
