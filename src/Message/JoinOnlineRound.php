<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineJoinMember;

/**
 * Joining an online round through the event's join link (docs/features/online-competitions/join-link.md §3.4) - a
 * signed-in player ($playerId) or a guest ($joinerName). $members are the partners of a pair/team round (the joiner is
 * not among them; none for a solo round), $country is the joiner's and the typed partners'. $knownParticipantToken is
 * the personal link this browser holds for the event (the join page's cookie) - a guest joining a second round stays
 * the same participant. Serialised with every other participant write of the event. The handler answers
 * OnlineJoinOutcome.
 */
readonly final class JoinOnlineRound implements SerializedByLock
{
    /**
     * @param list<OnlineJoinMember> $members
     */
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $joinToken,
        public null|string $playerId,
        public null|string $joinerName,
        public null|string $country,
        public array $members,
        public null|string $teamName,
        public null|string $email,
        public null|string $knownParticipantToken,
        // The language the personal link is mailed in
        public string $locale = 'en',
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
