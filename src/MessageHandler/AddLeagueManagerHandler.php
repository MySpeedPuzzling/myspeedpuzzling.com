<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueManager;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Repository\LeagueManagerRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use SpeedPuzzling\Web\Value\League\LeagueManagerAddition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddLeagueManagerHandler
{
    // Far above any real league - only stops a runaway form
    public const int MAX_MANAGERS = 50;

    public function __construct(
        private LeagueRepository $leagueRepository,
        private PlayerRepository $playerRepository,
        private LeagueManagerRepository $leagueManagerRepository,
        private LeagueHomeAccess $leagueHomeAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueAccessDenied when the acting player is not on the home's team
     */
    public function __invoke(AddLeagueManager $message): LeagueManagerAddition
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $this->leagueHomeAccess->assertCanEdit($message->actingPlayerId, $league->series, $league->organization);

        try {
            $player = $this->playerRepository->get($message->playerId);
        } catch (PlayerNotFound) {
            return LeagueManagerAddition::UnknownPlayer;
        }

        if ($this->leagueHomeAccess->isOnHomeTeam($player->id->toString(), $league->series, $league->organization)) {
            return LeagueManagerAddition::HomeTeam;
        }

        if ($this->leagueManagerRepository->findOne($league, $player) !== null) {
            return LeagueManagerAddition::AlreadyManager;
        }

        if ($this->leagueManagerRepository->countOf($league) >= self::MAX_MANAGERS) {
            return LeagueManagerAddition::LimitReached;
        }

        $this->leagueManagerRepository->save(new LeagueManager(
            id: Uuid::uuid7(),
            league: $league,
            player: $player,
            addedBy: $this->playerRepository->get($message->actingPlayerId),
            addedAt: $this->clock->now(),
        ));

        return LeagueManagerAddition::Added;
    }
}
