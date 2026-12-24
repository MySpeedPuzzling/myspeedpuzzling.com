<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Somebody registered without an account changes their name or country by their personal link (docs/features/
 * competitions-management/registration.md "Without an account"). `$shownName` and `$shownCountry` are what the page showed
 * them: what they left as it was stays, also when the organiser corrected it meanwhile.
 */
readonly final class RenameGuestRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $registrationId,
        public string $name,
        public null|string $country,
        public string $shownName,
        public null|string $shownCountry,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
