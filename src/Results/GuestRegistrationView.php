<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * A registration without an account as its personal link shows it (docs/features/competitions-management/registration.md
 * "Without an account"). A connected one names nobody's profile.
 */
readonly final class GuestRegistrationView
{
    public function __construct(
        public string $id,
        public string $competitionId,
        // As the organiser has it now, once confirmed
        public string $name,
        public null|string $country,
        /** @var list<string> asked for, until the confirmation */
        public array $roundIds,
        public DateTimeImmutable $requestedAt,
        public null|string $participantId,
        public bool $isRemoved,
        public bool $isConnected,
        // A result, or a row of their own list: only the organiser changes it
        public bool $isTheOrganisers,
        public null|RegistrationStatus $status,
        public null|int $waitlistPosition,
        public null|string $claimToken,
        public null|string $onlineToken,
        // Personal data: only for the page of the person themselves
        public null|string $phone = null,
        // To the organiser's own questions: they wait here for the confirmation
        public RegistrationOwnAnswers $ownAnswers = new RegistrationOwnAnswers(),
        // The pairs and teams they wrote down, too (RegistrationAnswers::$teams)
        public RegistrationOwnAnswers $teams = new RegistrationOwnAnswers(),
    ) {
    }

    /**
     * - `pending`: waits for the confirmation; `expired`: not confirmed in time;
     * - `removed`: the organiser took the person off; `connected`: an account manages it now;
     * - `registered`
     */
    public function state(DateTimeImmutable $now): string
    {
        return match (true) {
            $this->participantId === null => $this->expiresAt() <= $now ? 'expired' : 'pending',
            $this->isRemoved => 'removed',
            $this->isConnected => 'connected',
            default => 'registered',
        };
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->requestedAt->modify(sprintf('+%d hours', GuestRegistration::CONFIRM_WITHIN_HOURS));
    }

    public function isWaiting(): bool
    {
        return $this->status === RegistrationStatus::Waitlisted;
    }

    public function isPaid(): bool
    {
        return $this->status === RegistrationStatus::Paid;
    }
}
