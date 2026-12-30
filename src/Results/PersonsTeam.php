<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;

/** The pair or team somebody is in at one round of an event (GetPersonsTeams) */
readonly final class PersonsTeam
{
    public function __construct(
        public string $roundName,
        public null|GeneratedRoundName $generatedRoundName,
        // Null: the organiser has not named it
        public null|string $name,
        /** @var list<string> the others in it */
        public array $mates,
    ) {
    }
}
