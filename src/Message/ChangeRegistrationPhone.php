<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Somebody registered with an account changes or removes the phone number they gave (docs/features/competitions-management/
 * registration.md "Phone number"). Without an account their link does it (RenameGuestRegistration).
 */
readonly final class ChangeRegistrationPhone implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public string $phone,
        // What the page showed: left as it was, an organiser's correction made meanwhile stays
        public string $shownPhone,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
