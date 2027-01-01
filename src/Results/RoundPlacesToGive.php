<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Whether the organiser has a place in a round for somebody who waits (docs/features/competitions-management/registration.md
 * "Per round"): the round's own limit, and the event's for whoever has no spot at the event yet. Above a limit they may give
 * one too, but are asked first - on the round's page and at the check-in alike.
 */
readonly final class RoundPlacesToGive
{
    public function __construct(
        private RegistrationRound $round,
        private CompetitionRegistrationCounts $event,
        private null|int $eventCapacity,
    ) {
    }

    public function hasOneFor(RoundRegistrant $person): bool
    {
        return $this->round->hasNoFreePlace() === false && $this->isEventFullFor($person) === false;
    }

    /**
     * @param array<RoundRegistrant> $waiting
     */
    public function hasOneForSomebody(array $waiting): bool
    {
        return array_any($waiting, $this->hasOneFor(...));
    }

    /**
     * Above the head of the waitlist: is there anything to give?
     *
     * @param array<RoundRegistrant> $waiting
     */
    public function summary(array $waiting): TranslatableMessage
    {
        return new TranslatableMessage('round_registration.manage.' . match (true) {
            $this->hasOneForSomebody($waiting) => 'waiting_free',
            $this->round->hasNoFreePlace() => 'waiting_full',
            default => 'waiting_event_full',
        });
    }

    /**
     * What the organiser is asked before giving the place - null: it is free and nobody is passed
     */
    public function question(RoundRegistrant $person, string $nameOfFirst): null|TranslatableMessage
    {
        $isFirst = $person->waitlistPosition === 1;
        $isRoundFull = $this->round->hasNoFreePlace();
        $isEventFull = $this->isEventFullFor($person);

        if ($isFirst && $isRoundFull === false && $isEventFull === false) {
            return null;
        }

        $question = match (true) {
            $isRoundFull => 'give_over',
            $isEventFull => 'give_over_event',
            default => 'give',
        };

        return new TranslatableMessage('round_registration.manage.' . $question . ($isFirst ? '' : '_first'), [
            '%name%' => $person->name,
            '%first%' => $nameOfFirst,
            '%taken%' => $isRoundFull ? $this->round->taken : $this->event->placesTaken(),
            '%capacity%' => $isRoundFull ? $this->round->capacity : $this->eventCapacity,
        ]);
    }

    /** Somebody going already has the event's spot - the others of a whole pair or team need theirs */
    private function isEventFullFor(RoundRegistrant $person): bool
    {
        return $person->spotsNeeded() > 0 && $this->event->hasRoomFor($this->eventCapacity, $person->spotsNeeded()) === false;
    }
}
