<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

#[AsMessageHandler]
readonly final class MoveLeagueHomeHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueHomeAccess $leagueHomeAccess,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Checks the acting player's rights on the target home only; the current home is the controller's LEAGUE_EDIT
     * (LeagueEditVoter) - the internal API (no acting player) and admins move freely.
     *
     * @throws LeagueNotFound
     * @throws LeagueHomeInvalid
     * @throws LeagueAccessDenied
     */
    public function __invoke(MoveLeagueHome $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        [$series, $organization] = $this->leagueHomeAccess->resolve($message->seriesId, $message->organizationId);
        $this->leagueHomeAccess->assertCanEdit($message->actingPlayerId, $series, $organization);

        $league->moveHome($series, $organization);

        if ($league->isRanking()) {
            // Other events make its points now - once it is committed, in a transaction of its own
            $this->messageBus->dispatch(new RecalculateRanking($message->leagueId), [new DispatchAfterCurrentBusStamp(), new TransportNamesStamp(['sync'])]);
        }
    }
}
