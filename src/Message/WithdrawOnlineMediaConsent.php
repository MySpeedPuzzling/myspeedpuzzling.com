<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The person withdrew their consent to the online competition's evidence photos of this entry (privacy policy, on a
 * request to support - docs/features/online-competitions/media-consent-withdrawal.md): recorded on the participant, so
 * no new photo of it is accepted from then on. Sent before DeleteOnlineMediaOfParticipant deletes the ones taken.
 */
readonly final class WithdrawOnlineMediaConsent implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
