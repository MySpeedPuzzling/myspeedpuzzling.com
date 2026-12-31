<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationQuestion;

/** Who is in somebody's pair or team, which places are free and who is asked for on them (registration.md "Own questions") */
readonly final class TeamPlaces
{
    public function __construct(
        public PersonsTeam $team,
        /** @var array<int, null|TeammateWish> number after whoever is in it => who is asked for, null: nobody yet */
        public array $free,
        // The last one they asked for in vain, while somebody else may be asked for
        public null|TeammateWish $declined,
    ) {
    }

    public static function of(PersonsTeam $team, RegistrationQuestion $question): self
    {
        $free = [];

        if ($question->asksPeople) {
            $waiting = $team->isNameOpen ? array_values(array_filter($team->wishes, static fn (TeammateWish $wish): bool => $wish->isDeclined === false)) : [];

            for ($number = count($team->mates) + 1; $number <= $team->partners; $number++) {
                $free[$number] = array_shift($waiting);
            }
        }

        return new self($team, $free, $team->isNameOpen && in_array(null, $free, true)
            ? array_find(array_reverse($team->wishes), static fn (TeammateWish $wish): bool => $wish->isDeclined)
            : null);
    }

    /** Until the round begins and while it has no result */
    public function canAsk(): bool
    {
        return $this->team->isNameOpen && in_array(null, $this->free, true);
    }
}
