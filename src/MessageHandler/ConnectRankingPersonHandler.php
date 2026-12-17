<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\RankingAccountTaken;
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
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     * @throws PlayerNotFound
     * @throws RankingPeopleNotOne
     * @throws RankingAccountTaken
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

        // Somebody else here has it: maybe they are one person - the organiser sees who it is before they melt together
        if ($theirs !== null) {
            throw new RankingAccountTaken($theirs->id->toString());
        }

        $this->answers->connect($league, $person, $player);
    }
}
