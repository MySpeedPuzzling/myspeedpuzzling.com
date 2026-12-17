<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingAnswers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ConnectRankingPersonHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private PlayerRepository $playerRepository,
        private RankingAnswers $answers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     * @throws PlayerNotFound
     * @throws RankingPeopleNotOne
     */
    public function __invoke(ConnectRankingPerson $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $person = $this->repository->person($league, $message->personId);
        $player = $this->playerRepository->getByCode($message->playerCode);
        $theirs = $this->repository->personOfPlayer($league, $player);

        if ($theirs === $person) {
            return;
        }

        if ($person->player !== null) {
            throw new RankingPeopleNotOne(RankingPeopleNotOne::TWO_ACCOUNTS);
        }

        if ($theirs !== null) {
            $this->answers->merge($league, $theirs, $person);

            return;
        }

        $person->linkAccount($player, byOrganiser: true);
        $league->rankingChanged($this->clock->now());
    }
}
