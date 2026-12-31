<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/** Somebody asked for on a free place of a person's pair or team, as that person may see it (GetPersonsTeams) */
readonly final class TeammateWish
{
    public function __construct(
        public string $id,
        // Null: another one of them asked - whom they wrote only they and the organisers read
        public null|string $name,
        // The organisers did not add them. Only ever the reader's own
        public bool $isDeclined,
    ) {
    }

    public function isMine(): bool
    {
        return $this->name !== null;
    }
}
