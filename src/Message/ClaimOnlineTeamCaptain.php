<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A pair's/team's member's phone makes the first contact with an online round while the team has no captain
 * (docs/features/online-competitions/join-link.md §3.3): their member row becomes the captain's - the row the team's one
 * online entry hangs on. Under the event's participants lock (a team write), so two members' first contacts at the same
 * moment make one captain: the later one finds it set and changes nothing.
 *
 * With a fresh EntityManager: the request already read the team (OnlineAccess - no captain yet), and Doctrine would
 * hand the handler that object again instead of the row another request's claim committed meanwhile - the cleared
 * manager reads it after the lock is taken.
 */
readonly final class ClaimOnlineTeamCaptain implements SerializedByLock, RequiresFreshEntityManagerState
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
