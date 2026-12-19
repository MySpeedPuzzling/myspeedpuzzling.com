<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Make my time-lapse" switched on or off on the compete page (docs/features/online-competitions/venue.md §5,
 * `POST /api/compete/{token}/timelapse`): the person's own consent to the time-lapse pictures of camera rounds, apart
 * from the evidence photos (CompetitionParticipant::$onlineTimelapseConsentAt).
 */
readonly final class ChangeOnlineTimelapseConsent implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $participantId,
        public bool $given,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
