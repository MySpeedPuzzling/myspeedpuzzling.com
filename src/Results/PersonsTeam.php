<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;

/** The pair or team somebody is in at one round of an event (GetPersonsTeams) */
readonly final class PersonsTeam
{
    public function __construct(
        public string $id,
        public string $roundName,
        public null|GeneratedRoundName $generatedRoundName,
        // As the event's public pages show it. Null: nobody has named it
        public null|string $name,
        // As it is kept, for whoever is in it and changes it
        public string $nameToChange,
        // Until its round begins and while it has no result: from then on the name stands on boards and in results
        public bool $isNameOpen,
        /** @var list<string> the others in it */
        public array $mates,
    ) {
    }
}
