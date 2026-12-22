<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Somebody without an account asks to be registered (docs/features/competitions-management/registration.md "Without an
 * account"): kept apart from the event's people until the e-mailed link is confirmed (ConfirmGuestRegistration). Never says
 * whether the address is registered already.
 */
readonly final class RequestGuestRegistration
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
    ) {
    }
}
