<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Repository\LeagueManagerRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveLeagueManagerHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private PlayerRepository $playerRepository,
        private LeagueManagerRepository $leagueManagerRepository,
        private LeagueHomeAccess $leagueHomeAccess,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueAccessDenied when the acting player is not on the home's team
     */
    public function __invoke(RemoveLeagueManager $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $this->leagueHomeAccess->assertCanEdit($message->actingPlayerId, $league->series, $league->organization);

        try {
            $manager = $this->leagueManagerRepository->findOne($league, $this->playerRepository->get($message->playerId));
        } catch (PlayerNotFound) {
            return;
        }

        if ($manager !== null) {
            $this->leagueManagerRepository->delete($manager);
        }
    }
}
