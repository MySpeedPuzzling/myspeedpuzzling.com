<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\RegistrationAnswers;

/**
 * Somebody without an account asks to be registered (docs/features/competitions-management/registration.md "Without an
 * account"): kept apart from the event's people until the e-mailed link is confirmed (ConfirmGuestRegistration). Never says
 * whether the address is registered already.
 */
readonly final class RequestGuestRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public null|string $country,
        public string $email,
        public string $locale,
        /** @var list<string> only where people choose their rounds */
        public array $roundIds = [],
        public null|string $divisionId = null,
        public RegistrationAnswers $answers = new RegistrationAnswers(),
    ) {
    }

    /** The form sent twice at once makes one request; a stranger's form never waits for the event's own lock */
    public function lockKey(): string
    {
        $email = ParticipantEmail::read($this->email);

        return 'guest-registration-' . strtolower($this->competitionId) . '-' . hash('sha256', is_string($email) ? $email : $this->email);
    }
}
