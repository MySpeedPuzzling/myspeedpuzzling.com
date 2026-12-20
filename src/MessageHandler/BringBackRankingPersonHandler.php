<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\BringBackRankingPerson;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class BringBackRankingPersonHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(BringBackRankingPerson $message): void
    {
        $league = $this->repository->ranking($message->leagueId);

        foreach ($this->repository->takenOut($league) as $person) {
            if ($person->id->toString() === strtolower($message->takenOutId)) {
                $this->repository->delete($person);
            }
        }
    }
}
