<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * A participant's managed registration (docs/features/competitions-management/registration.md) - only on an event
 * that manages registration. A row without a stored status holds a spot: it reads as reserved.
 */
readonly final class ParticipantsSheetRegistration implements \JsonSerializable
{
    public function __construct(
        public RegistrationStatus $status,
        public null|DateTimeImmutable $registeredAt,
        // Kept after a cancelled registration too - "paid on …, before the registration was cancelled"
        public null|DateTimeImmutable $paidAt,
        public null|DateTimeImmutable $checkedInAt,
        // 1-based place in the event's waitlist (GetEventAttendance's order: registered_at, none first, then id) - only
        // while waitlisted and not removed, null otherwise
        public null|int $waitlistPosition = null,
        // Where people choose their rounds (registration.md "Per round"): their places and waits, and what they paid ahead
        public null|PersonsRounds $rounds = null,
    ) {
    }

    /**
     * People choose their rounds: paid = they owe nothing, with a place or before they have one. Not paid, the date is the
     * organiser's record of a payment from before a cancelled registration
     */
    public static function byRound(RegistrationStatus $eventStatus, null|DateTimeImmutable $registeredAt, null|int $waitlistPosition, PersonsRounds $rounds, null|DateTimeImmutable $eventPaidAt = null, null|DateTimeImmutable $eventCheckedInAt = null): self
    {
        $status = $rounds->statusAtTheEvent($eventStatus);

        return new self(
            status: $status,
            registeredAt: $registeredAt,
            paidAt: $status === RegistrationStatus::Paid ? $rounds->lastPaidAt() : $eventPaidAt,
            checkedInAt: $rounds->places() === [] ? $eventCheckedInAt : null,
            waitlistPosition: $waitlistPosition,
            rounds: $rounds,
        );
    }

    /**
     * @return array{status: string, registeredAt: null|string, paidAt: null|string, checkedInAt: null|string, waitlistPosition: null|int, rounds?: list<array{round: string, status: string, registeredAt: null|string, paidAt: null|string, checkedInAt: null|string, waitlistPosition: null|int, team?: array{id: null|string, captain: null|string, places: int, people: list<string>, name: null|string}, teamWaiting?: true}>, paidAhead?: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'status' => $this->status->value,
            'registeredAt' => $this->registeredAt?->format(DateTimeImmutable::ATOM),
            'paidAt' => $this->paidAt?->format(DateTimeImmutable::ATOM),
            'checkedInAt' => $this->checkedInAt?->format(DateTimeImmutable::ATOM),
            'waitlistPosition' => $this->waitlistPosition,
            ...($this->rounds !== null ? ['rounds' => array_map(static fn (RoundRegistrant $round): array => [
                'round' => $round->roundId,
                'status' => $round->status->value,
                'registeredAt' => $round->registeredAt?->format(DateTimeImmutable::ATOM),
                'paidAt' => $round->paidAt?->format(DateTimeImmutable::ATOM),
                'checkedInAt' => $round->checkedInAt?->format(DateTimeImmutable::ATOM),
                'waitlistPosition' => $round->waitlistPosition,
                // Registered as a whole pair or team, or waiting with one: who else was written down, and its name
                ...($round->team !== null ? ['team' => [
                    'id' => $round->team->teamId,
                    'captain' => $round->team->captainParticipantId,
                    'places' => $round->team->places,
                    'people' => $round->team->teammates,
                    'name' => $round->team->name,
                ]] : []),
                ...($round->hasTeamWaiting ? ['teamWaiting' => true] : []),
            ], array_values($this->rounds->rounds)), 'paidAhead' => count($this->rounds->paidAhead)] : []),
        ];
    }
}
