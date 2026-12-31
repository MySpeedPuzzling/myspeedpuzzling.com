<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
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
        private null|DateTimeImmutable $registeredAt = null,
    ) {
    }

    /**
     * @return list<string> their places and waits
     */
    public function roundIds(): array
    {
        return array_map(strval(...), array_keys($this->rounds->rounds ?? []));
    }

    /**
     * When they registered for what the question is about, so it was on their form if it existed by then. Null = never by themselves:
     * the organisers wrote them down
     */
    public function registeredFor(RegistrationQuestion $question): null|DateTimeImmutable
    {
        if ($this->rounds === null) {
            return $this->registeredAt;
        }

        $times = [];

        foreach ($this->rounds->rounds as $roundId => $registrant) {
            if ($registrant->registeredAt !== null && ($question->onlyChosenRounds === false || in_array($roundId, $question->roundIds, true))) {
                $times[] = $registrant->registeredAt;
            }
        }

        // Asked once, with the first of its rounds
        return $times === [] ? ($question->onlyChosenRounds ? null : $this->registeredAt) : min($times);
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
