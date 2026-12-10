<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Query\GetOnlineTeamMembers;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Before a phone of a pair's/team's member writes (events, media - the participant API's POSTs; a GET never writes), a
 * team that needs a captain in a round the request names gets one: this member, or the next eligible one
 * (ClaimOnlineTeamCaptain, docs/features/online-competitions/join-link.md §3.3). The current round costs nothing for a
 * solo entry or a team that has its captain - the link's lookup knows (OnlineAccessContext::$awaitsCaptain); another
 * round (a late flush) is asked under the lock. Once claimed, every member's cached heartbeat lookup is dropped: they
 * all hold the captain's row now.
 */
readonly final class OnlineTeamCaptainClaim
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private GetOnlineTeamMembers $getOnlineTeamMembers,
        private OnlineAccessLight $onlineAccessLight,
    ) {
    }

    /**
     * Every round the request writes to - not only the current one: a phone that was offline flushes the events of a
     * round after the next one became current, and they must land on that round's team entry
     *
     * @param list<mixed> $roundIds the round ids the request names (anything else is skipped - the handlers refuse it)
     */
    public function claimFor(OnlineAccessContext $access, array $roundIds): void
    {
        $currentRoundId = $access->round?->id->toString();
        $participantId = $access->participant->id->toString();
        $claimed = [];

        foreach ($roundIds as $roundId) {
            if (!is_string($roundId) || CanonicalUuid::isValid($roundId) === false) {
                continue;
            }

            $roundId = strtolower($roundId);

            // The current round: the link's lookup knows - a solo entry or a team with its captain costs nothing
            if (isset($claimed[$roundId]) || ($roundId === $currentRoundId && $access->awaitsCaptain === false)) {
                continue;
            }

            $claimed[$roundId] = true;
            $newCaptain = $this->messageBus->dispatch(new ClaimOnlineTeamCaptain(
                competitionId: $access->competition->id->toString(),
                roundId: $roundId,
                participantId: $participantId,
            ))->last(HandledStamp::class)?->getResult();

            if ($newCaptain === true) {
                $this->forgetTeamLinks($participantId, $roundId);
            }
        }
    }

    /**
     * Every member's cached heartbeat lookup goes - called once a change of the team's online entry is committed
     */
    public function forgetTeamLinks(string $participantId, string $roundId): void
    {
        foreach ($this->getOnlineTeamMembers->tokensOf($participantId, $roundId) as $token) {
            $this->onlineAccessLight->forget($token);
        }
    }
}
