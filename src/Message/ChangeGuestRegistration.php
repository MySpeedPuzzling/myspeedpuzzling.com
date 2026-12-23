<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Somebody registered without an account changes their name, country or rounds by their personal link (docs/features/
 * competitions-management/registration.md "Without an account"). A round of theirs named in neither list stays as it is.
 */
readonly final class ChangeGuestRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $registrationId,
        public string $name,
        public null|string $country,
        /** @var list<string> */
        public array $addRoundIds = [],
        /** @var list<string> */
        public array $cancelRoundIds = [],
        public null|string $divisionId = null,
        /** @var list<string> payments they were told go with what they give back (ChooseRegistrationRounds) */
        public array $releasedPayments = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
