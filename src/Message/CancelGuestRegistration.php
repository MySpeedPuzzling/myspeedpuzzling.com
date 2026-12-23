<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Somebody registered without an account cancels by their personal link - or says they never asked for it
 * (docs/features/competitions-management/registration.md "Without an account"). Their address is deleted at once.
 */
readonly final class CancelGuestRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $registrationId,
        /** @var list<string> payments they were told go with it (LeaveCompetition) */
        public array $releasedPayments = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
