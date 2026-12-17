<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class NameRankingPersonHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     */
    public function __invoke(NameRankingPerson $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->repository->person($league, $message->personId)->showAs($message->shownName);
        $league->rankingChanged($this->clock->now());
    }
}
