<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A round as the registration by rounds sees it (GetRegistrationRounds) - how full it is and whether it is offered.
 */
readonly final class RegistrationRound
{
    public function __construct(
        public string $id,
        public string $name,
        public RoundCategory $category,
        public DateTimeImmutable $startsAt,
        // The start on the wall clock of $timezone
        public DateTimeImmutable $localStart,
        public string $timezone,
        public bool $startTimeKnown,
        public bool $dayKnown,
        // The place of its league night, when it has one
        public null|string $place,
        // Null = no limit of its own
        public null|int $capacity,
        public bool $leftOut,
        // Not started yet (RoundStartWindow)
        public bool $isAhead,
        public int $taken,
        public int $waiting,
        /** @var list<RoundDivision> the divisions the round uses */
        public array $divisions,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $generatedName = null,
        // One person registers the whole pair or team, which takes so many places of the event - $capacity, $taken and $waiting
        // are pairs or teams then. Null = people
        public null|int $teamPlaces = null,
        // How many people a pair or team has; null = one person, or nobody said yet
        public null|int $teamSize = null,
    ) {
    }

    public function registersWholeTeams(): bool
    {
        return $this->teamPlaces !== null;
    }

    /** "12 of 40 spots taken", or "3 of 10 teams": in what the round counts */
    public function takenWords(): TranslatableMessage
    {
        if ($this->registersWholeTeams()) {
            return $this->capacity === null
                ? new TranslatableMessage('whole_team.settings.taken.' . $this->category->value, ['%count%' => $this->taken])
                : new TranslatableMessage('whole_team.manage.taken_of.' . $this->category->value, ['%taken%' => $this->taken, '%capacity%' => $this->capacity]);
        }

        return $this->capacity === null
            ? new TranslatableMessage('round_registration.settings.taken', ['%count%' => $this->taken])
            : new TranslatableMessage('round_registration.places_taken', ['%taken%' => $this->taken, '%capacity%' => $this->capacity]);
    }

    /** Somebody has a place in it or waits for one: how people register for it stays (WholeTeamRounds) */
    public function isSomebodyIn(): bool
    {
        return $this->taken + $this->waiting > 0;
    }

    public function isOffered(): bool
    {
        return $this->leftOut === false && $this->isAhead;
    }

    /**
     * Full for the next person: a place that got free belongs to the people already waiting.
     */
    public function isFull(): bool
    {
        return $this->capacity !== null && $this->taken + $this->waiting >= $this->capacity;
    }

    public function hasRoomFor(int $people): bool
    {
        return $this->capacity === null || $this->taken + $this->waiting + $people <= $this->capacity;
    }

    /** Somebody gives back a place in it, or their turn in the queue */
    public function withoutOne(bool $isWaiting): self
    {
        return clone($this, $isWaiting ? ['waiting' => max(0, $this->waiting - 1)] : ['taken' => max(0, $this->taken - 1)]);
    }

    /** Places nobody holds, null without a limit */
    public function free(): null|int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->taken);
    }

    /** Every place of its own limit is taken - whoever waits: isFull() */
    public function hasNoFreePlace(): bool
    {
        return $this->capacity !== null && $this->taken >= $this->capacity;
    }

    public function takenPercent(): int
    {
        return $this->capacity === null || $this->capacity <= 0 ? 0 : (int) min(100, round($this->taken / $this->capacity * 100));
    }

    public function month(): string
    {
        return $this->localStart->format('Y-m');
    }
}
