<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Query\GetOnlineTeamMembers;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Before a phone of a pair's/team's member writes to the round (events, media - the participant API's POSTs; a GET never
 * writes), a team without a captain gets one: this member (ClaimOnlineTeamCaptain, docs/features/online-competitions/
 * join-link.md §3.3). Costs nothing for a solo entry or a team that has its captain - the link's lookup knows
 * (OnlineAccessContext::$awaitsCaptain). Once claimed, every member's cached heartbeat lookup is dropped: they all hold the
 * captain's row now.
 */
readonly final class OnlineTeamCaptainClaim
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private GetOnlineTeamMembers $getOnlineTeamMembers,
        private OnlineAccessLight $onlineAccessLight,
    ) {
    }

    public function claimIfNeeded(OnlineAccessContext $access): void
    {
        if ($access->awaitsCaptain === false || $access->round === null) {
            return;
        }

        $participantId = $access->participant->id->toString();
        $roundId = $access->round->id->toString();

        $claimed = $this->messageBus->dispatch(new ClaimOnlineTeamCaptain(
            competitionId: $access->competition->id->toString(),
            roundId: $roundId,
            participantId: $participantId,
        ))->last(HandledStamp::class)?->getResult();

        if ($claimed === true) {
            $this->forgetTeamLinks($participantId, $roundId);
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
