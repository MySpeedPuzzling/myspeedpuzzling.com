<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use DateTimeImmutable;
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
        /** @var null|list<RoundRegistrant> where people choose their rounds (registration.md "Per round"): their places and waits */
        public null|array $rounds = null,
    ) {
    }

    /**
     * People choose their rounds: the person's status is told from their rounds - paid = every place of theirs is. Without
     * a place, a payment or check-in noted for the event before they had one is said (RoundRegistrations::takePaymentAlong())
     *
     * @param list<RoundRegistrant> $rounds
     */
    public static function byRound(RegistrationStatus $eventStatus, null|DateTimeImmutable $registeredAt, null|int $waitlistPosition, array $rounds, null|DateTimeImmutable $eventPaidAt = null, null|DateTimeImmutable $eventCheckedInAt = null): self
    {
        $places = array_filter($rounds, static fn (RoundRegistrant $round): bool => $round->isWaiting() === false);
        $paid = $places !== [] ? array_all($places, static fn (RoundRegistrant $round): bool => $round->isPaid()) : $eventStatus === RegistrationStatus::Paid;
        $paidAt = array_filter($places !== [] ? array_map(static fn (RoundRegistrant $round): null|DateTimeImmutable => $round->paidAt, $places) : [$eventPaidAt]);

        return new self(
            status: $eventStatus === RegistrationStatus::Waitlisted ? $eventStatus : ($paid ? RegistrationStatus::Paid : RegistrationStatus::Reserved),
            registeredAt: $registeredAt,
            paidAt: $paid && $paidAt !== [] ? max($paidAt) : null,
            checkedInAt: $places === [] ? $eventCheckedInAt : null,
            waitlistPosition: $waitlistPosition,
            rounds: $rounds,
        );
    }

    /**
     * @return array{status: string, registeredAt: null|string, paidAt: null|string, checkedInAt: null|string, waitlistPosition: null|int, rounds?: list<array{round: string, status: string, registeredAt: null|string, paidAt: null|string, checkedInAt: null|string, waitlistPosition: null|int}>}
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
            ], $this->rounds)] : []),
        ];
    }
}
