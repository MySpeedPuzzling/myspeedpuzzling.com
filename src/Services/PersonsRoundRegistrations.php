<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundPayment;

/**
 * What is noted of one person and the rounds of their event, loaded once for a change of it (RoundRegistrations): a row
 * made on the way is found again without asking the database, so there is never a second one for the same round.
 */
final class PersonsRoundRegistrations
{
    /** @var array<string, CompetitionRoundRegistration> round id => registration */
    private array $ofRounds = [];

    /** @var array<string, CompetitionRoundRegistration> registration id => a payment without a round */
    private array $withoutRound = [];

    /**
     * @param list<CompetitionRoundRegistration> $registrations every one of theirs
     */
    public function __construct(
        private readonly CompetitionParticipant $participant,
        array $registrations,
        private readonly CompetitionRoundRegistrationRepository $repository,
    ) {
        foreach ($registrations as $registration) {
            if ($registration->round !== null) {
                $this->ofRounds[$registration->round->id->toString()] = $registration;
            } else {
                $this->withoutRound[$registration->id->toString()] = $registration;
            }
        }
    }

    public function find(string $roundId): null|CompetitionRoundRegistration
    {
        return $this->ofRounds[$roundId] ?? null;
    }

    /** The one of the round, made when there is none */
    public function of(CompetitionRound $round): CompetitionRoundRegistration
    {
        return $this->ofRounds[$round->id->toString()] ??= $this->create($round);
    }

    /**
     * @return array<string, CompetitionRoundRegistration> round id => registration
     */
    public function ofRounds(): array
    {
        return $this->ofRounds;
    }

    /** A payment that is for no round of the event yet - or a second one for a round that has one */
    public function payWithoutRound(DateTimeImmutable $at): void
    {
        $payment = $this->create(null);
        $payment->pay($at);
        $this->withoutRound[$payment->id->toString()] = $payment;
    }

    /**
     * @return list<RoundPayment> the first one first
     */
    public function payments(): array
    {
        $payments = [];

        foreach ([...array_values($this->ofRounds), ...array_values($this->withoutRound)] as $registration) {
            if ($registration->paidAt !== null) {
                $payments[] = new RoundPayment($registration->id->toString(), $registration->round?->id->toString(), $registration->paidAt);
            }
        }

        usort($payments, static fn (RoundPayment $one, RoundPayment $other): int => [$one->paidAt, $one->id] <=> [$other->paidAt, $other->id]);

        return $payments;
    }

    /**
     * @param list<RoundPayment> $payments of theirs - the only way one goes
     */
    public function takePaymentsBack(array $payments): void
    {
        foreach ($payments as $payment) {
            foreach ($this->ofRounds as $registration) {
                if ($registration->id->toString() === $payment->id) {
                    $registration->takePaymentBack();
                }
            }

            if (isset($this->withoutRound[$payment->id])) {
                $this->withoutRound[$payment->id]->takePaymentBack();
                $this->repository->delete($this->withoutRound[$payment->id]);
                unset($this->withoutRound[$payment->id]);
            }
        }
    }

    private function create(null|CompetitionRound $round): CompetitionRoundRegistration
    {
        $registration = new CompetitionRoundRegistration(Uuid::uuid7(), $this->participant, $round);
        $this->repository->save($registration);

        return $registration;
    }
}
