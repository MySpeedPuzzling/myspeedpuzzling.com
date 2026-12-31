<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PeopleToChoose
{
    public function __construct(
        /** @var list<TeamToChoose> */
        public array $teams,
        /** @var list<PersonToChoose> */
        public array $people,
        /** @var list<string> the values of those ticked, teams never */
        public array $chosen,
        // How many can still be added
        public int $room,
    ) {
    }

    public function isChosen(PersonToChoose $person): bool
    {
        return in_array($person->value, $this->chosen, true);
    }
}
