<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

/**
 * A picture of a solve recorded in advance is about to be uploaded (docs/features/online-competitions/venue-parts.md §7):
 * its row and object key - the presigned address follows. The sibling of RegisterOnlineMedia, with the run's own rules and
 * limits.
 */
readonly final class RegisterAdvanceMedia implements SerializedByLock
{
    public function __construct(
        public string $mediaId,
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public OnlineMediaKind $kind,
        public int $takenMs,
        public int $bytes,
        public string $contentType,
        public null|string $relatedEventId = null,
        public null|string $supersededMediaId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
