<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The reader's own pair or team in a round where one person registers the whole one, or the one they wait with
 * (GetOwnWholeTeams, docs/features/competitions-management/registration.md "One person registers the whole pair or team")
 */
readonly final class OwnWholeTeam
{
    public null|OwnTeammate $captain;

    public string $roundId;

    public function __construct(
        public RegistrationRound $round,
        // Whose row it is: the reader's
        public string $participantId,
        public bool $isPair,
        // It has no places yet
        public bool $isWaiting,
        public null|string $name,
        public int $places,
        public bool $isPaid,
        /** @var list<OwnTeammate> the reader first, then whoever looks after it */
        public array $people,
        // The round is ahead and has no result of theirs
        public bool $isAhead,
        // ... and the last day for changes is not over
        public bool $takesChanges,
        // The event has an entry fee or says how to pay
        public bool $asksForPayment = false,
    ) {
        $this->roundId = $round->id;
        $this->captain = array_find($people, static fn (OwnTeammate $person): bool => $person->isCaptain);
    }

    public function isLedByReader(): bool
    {
        return $this->captain?->isReader === true;
    }

    /**
     * @return list<int> the numbers of the places nobody is known for
     */
    public function freePlaces(): array
    {
        $people = count($this->people);

        return $people < $this->places ? range($people + 1, $this->places) : [];
    }

    /**
     * @return list<OwnTeammate> who can look after it when the captain does not any more
     */
    public function nextCaptains(): array
    {
        return $this->isLedByReader() ? array_values(array_filter($this->people, static fn (OwnTeammate $person): bool => $person->mayLookAfterTheTeam)) : [];
    }

    /**
     * Who lost their place with them when the captain cancels all of it
     *
     * @return list<string>
     */
    public function othersNames(): array
    {
        return array_values(array_map(
            static fn (OwnTeammate $person): string => $person->name,
            array_filter($this->people, static fn (OwnTeammate $person): bool => $person->isReader === false),
        ));
    }

    public function find(string $participantId): null|OwnTeammate
    {
        return array_find($this->people, static fn (OwnTeammate $person): bool => $person->participantId === strtolower($participantId));
    }

    /** `pair` or `team`: the last part of a translation key */
    public function kind(): string
    {
        return $this->isPair ? 'pair' : 'team';
    }
}
