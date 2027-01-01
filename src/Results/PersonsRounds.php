<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * What one person has at an event where people choose their rounds: their places and waits, each place with what pays for
 * it, and what they paid ahead (docs/features/competitions-management/registration.md "Per round")
 */
readonly final class PersonsRounds
{
    public function __construct(
        /** @var array<string, RoundRegistrant> round id => their place or wait there, by the rounds' start */
        public array $rounds = [],
        /** @var list<RoundPayment> no place of theirs needs them: for the next one they get */
        public array $paidAhead = [],
    ) {
    }

    /**
     * @return array<string, RoundRegistrant>
     */
    public function places(): array
    {
        return array_filter($this->rounds, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false);
    }

    /**
     * @return array<string, RoundRegistrant>
     */
    public function waits(): array
    {
        return array_filter($this->rounds, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting());
    }

    /**
     * Every payment of theirs, the first one first - not the one of a pair or team they are in: that is the team's
     *
     * @return non-empty-list<RoundPayment>|array{}
     */
    public function payments(): array
    {
        $payments = $this->paidAhead;

        foreach ($this->rounds as $registrant) {
            if ($registrant->payment !== null) {
                $payments[] = $registrant->payment;
            }
        }

        usort($payments, static fn (RoundPayment $one, RoundPayment $other): int => [$one->paidAt, $one->id] <=> [$other->paidAt, $other->id]);

        return $payments;
    }

    /** They owe nothing: every place is paid, or there is a payment and no place yet */
    public function isPaid(): bool
    {
        return $this->isAnythingPaid() && $this->owes() === false;
    }

    /** What is said of them as a whole where one word has to do - the participants sheet, the export */
    public function statusAtTheEvent(null|RegistrationStatus $status): RegistrationStatus
    {
        return match (true) {
            $status === RegistrationStatus::Waitlisted => $status,
            $this->isPaid() => RegistrationStatus::Paid,
            default => RegistrationStatus::Reserved,
        };
    }

    public function isPartlyPaid(): bool
    {
        return $this->isAnythingPaid() && $this->owes();
    }

    /** Nothing pays for one of their places */
    public function owes(): bool
    {
        return array_any($this->places(), static fn (RoundRegistrant $registrant): bool => $registrant->isPaid() === false);
    }

    public function lastPaidAt(): null|DateTimeImmutable
    {
        $moments = array_filter([array_last($this->payments())?->paidAt, ...array_map(static fn (RoundRegistrant $registrant): null|DateTimeImmutable => $registrant->paidAt, array_values($this->places()))]);

        return $moments !== [] ? max($moments) : null;
    }

    private function isAnythingPaid(): bool
    {
        return $this->paidAhead !== [] || array_any($this->rounds, static fn (RoundRegistrant $registrant): bool => $registrant->payment !== null || $registrant->isPaid());
    }
}
