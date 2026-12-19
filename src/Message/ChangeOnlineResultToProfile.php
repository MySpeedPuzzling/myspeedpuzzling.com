<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Add my result to my profile" switched on or off (docs/features/online-competitions/venue-parts.md §1,
 * `POST /api/compete/{token}/profile`): the person's own switch, also written by "I'm ready" with the value it shows.
 * Every round of the event with an official result of theirs follows (AddOnlineResultToProfile after the commit) - off
 * takes an untouched result off the profile again, on adds what is missing.
 */
readonly final class ChangeOnlineResultToProfile implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $participantId,
        public bool $on,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
