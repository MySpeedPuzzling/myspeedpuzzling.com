<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationQuestion;

/**
 * Somebody registered, and whether they have a spot or wait for one
 */
readonly final class RegistrantInRounds
{
    public function __construct(
        public string $participantId,
        // On the event's waitlist
        private bool $isWaiting,
        // Where people choose their rounds
        private null|PersonsRounds $rounds = null,
    ) {
    }

    /**
     * @return list<string> their places and waits
     */
    public function roundIds(): array
    {
        return array_map(strval(...), array_keys($this->rounds->rounds ?? []));
    }

    /** A question for some rounds is counted by the spot in those: nobody needs a shirt for a round they only wait for */
    public function waitsFor(RegistrationQuestion $question): bool
    {
        if ($this->rounds === null) {
            return $this->isWaiting;
        }

        $places = array_keys($this->rounds->places());

        return $question->onlyChosenRounds ? array_intersect($places, $question->roundIds) === [] : $places === [];
    }
}
