<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Message\TidyStageMeeting;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The planned tidy of the public stage meeting (TidyStageMeeting): read again at its moment - a round deleted meanwhile
 * has nothing left to tidy, a start moved or called off leaves only the people who still stand there (the reconcile)
 */
#[AsMessageHandler]
readonly final class TidyStageMeetingHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private StageMeetingRemoval $stageMeetingRemoval,
    ) {
    }

    /**
     * @return list<string> the participants taken out
     */
    public function __invoke(TidyStageMeeting $message): array
    {
        try {
            $round = $this->competitionRoundRepository->get($message->roundId);
        } catch (CompetitionRoundNotFound) {
            return [];
        }

        return $this->stageMeetingRemoval->tidy($round);
    }
}
