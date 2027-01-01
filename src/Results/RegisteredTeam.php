<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A pair or team in a round where one person registers the whole one, or one that waits for the round (GetRegisteredTeams)
 */
readonly final class RegisteredTeam
{
    /** @var list<RoundPayment> what goes when the whole team is cancelled: not what somebody of it had paid for themselves */
    public array $ownPayments;

    public function __construct(
        // Null = it waits
        public null|string $teamId,
        // Null = the organisers look after it
        public null|string $captainParticipantId,
        // Taken as a whole; 0 = put together by the organisers, nobody more is awaited
        public int $places,
        // People going in it
        public int $people,
        /** @var list<RoundPayment> the team's own payment first, then what somebody paid for the round before they were in the team */
        public array $payments,
        /** @var list<string> while it waits: who else the captain wrote down */
        public array $teammates = [],
        // ... and the name they gave it
        public null|string $name = null,
    ) {
        $this->ownPayments = array_values(array_filter($payments, static fn (RoundPayment $payment): bool => $payment->isOfTeam));
    }

    public function payment(): null|RoundPayment
    {
        return $this->payments[0] ?? null;
    }

    public function isLedBy(string $participantId): bool
    {
        return $this->captainParticipantId === $participantId;
    }
}
